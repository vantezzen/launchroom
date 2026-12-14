<?php

declare(strict_types=1);

namespace App\Services\External;

use App\Contracts\SmtpProbe;
use App\Data\External\ExternalCheckData;
use App\Data\Services\ExternalSource;
use App\Enums\DatabaseEngine;
use App\Enums\External\ExternalCheckState;
use App\Enums\External\SmtpProbeOutcome;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Services\Http\UrlGuard;
use App\Support\External\ExternalCheckSpec;
use App\Support\External\ExternalPresetDefinition;
use App\Support\External\ExternalPresetVariables;
use App\Support\S3\SigV4;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use Throwable;

/**
 * The read-only check of an external service's values (D159), on save and
 * on "Check again", never on a timer. Provider APIs at the fixed hosts of
 * their preset files through SafeHttpClient (Postmark `GET /server`,
 * Stripe `GET /v1/balance`, …, D162) and SES `GetAccount`; an SMTP server by the host people entered, through the
 * address guard (public addresses only, docs/09 R5), with a login and
 * nothing sent. Databases and key/values aren't checked: a database login
 * from the control plane would be a new path for its credentials, from a
 * place the app doesn't run. Messages never echo a value.
 */
final readonly class ExternalServiceCheck
{
    public function __construct(
        private SafeHttpClient $http,
        private UrlGuard $guard,
        private SmtpProbe $smtp,
    ) {}

    /**
     * @param  array<string, string>  $rows  the service's values in one environment, key => plaintext
     */
    public function check(ExternalSource $source, #[SensitiveParameter] array $rows): ExternalCheckData
    {
        $host = ExternalPresetVariables::host($source, $rows);
        $preset = $source->definition();
        $check = $preset->check;

        [$state, $message] = match (true) {
            $check?->builtin === 'ses' => $this->ses($rows['AWS_REGION'] ?? '', $rows['AWS_ACCESS_KEY_ID'] ?? '', $rows['AWS_SECRET_ACCESS_KEY'] ?? ''),
            $check?->builtin === 'smtp' => $this->smtpServer($rows),
            $check instanceof ExternalCheckSpec => $this->http($preset, $check, $rows),
            $preset->isValues() => [ExternalCheckState::NotChecked, 'Nothing to check for keys and values.'],
            $preset->engine() instanceof DatabaseEngine => [ExternalCheckState::NotChecked, 'Not checked: launchroom doesn’t log in to databases from the dashboard. Your apps connect at their next deploy.'],
            default => [ExternalCheckState::NotChecked, "Not checked: {$preset->label()} has no read-only call launchroom makes. Your apps get the values at their next deploy."],
        };

        return new ExternalCheckData($state, $message, CarbonImmutable::now()->toIso8601String(), $host);
    }

    /**
     * A preset's GET at its fixed https URL (D162): headers name the
     * values, the outcomes read the answer. The URL never comes from
     * values (the catalog lint refuses a variable in it).
     *
     * @param  array<string, string>  $rows
     * @return array{ExternalCheckState, string}
     */
    private function http(ExternalPresetDefinition $preset, ExternalCheckSpec $check, #[SensitiveParameter] array $rows): array
    {
        $url = (string) $check->url;

        if (! str_starts_with($url, 'https://') || str_contains($url, '{')) {
            return [ExternalCheckState::NotChecked, "Not checked: {$preset->label()} has no read-only call launchroom makes."];
        }

        $headers = array_map(
            static fn (string $value): string => (string) preg_replace_callback('/\{([A-Z][A-Z0-9_]*)\}/', static fn (array $match): string => $rows[$match[1]] ?? '', $value),
            $check->headers,
        );
        $response = $this->call(fn (): Response => $this->client()->get($url, headers: $headers));

        if (! $response instanceof Response) {
            return [ExternalCheckState::Failed, "Could not reach {$preset->label()}."];
        }

        $body = $response->json();

        foreach ($check->outcomes as $outcome) {
            if ($outcome->matches($response->status(), $body)) {
                return [$outcome->passed ? ExternalCheckState::Passed : ExternalCheckState::Failed, $outcome->message];
            }
        }

        return [ExternalCheckState::Failed, "{$preset->label()} answered {$response->status()}."];
    }

    /**
     * @return array{ExternalCheckState, string}
     */
    private function ses(string $region, #[SensitiveParameter] string $accessKeyId, #[SensitiveParameter] string $secretAccessKey): array
    {
        if (preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/D', $region) !== 1) {
            return [ExternalCheckState::Failed, 'The region isn’t an AWS region.'];
        }

        $host = "email.{$region}.amazonaws.com";
        $path = '/v2/email/account';
        $headers = SigV4::sign('GET', $host, $path, [], [], hash('sha256', ''), $region, $accessKeyId, $secretAccessKey, CarbonImmutable::now(), 'ses');
        $response = $this->call(fn (): Response => $this->client()->sendRaw('GET', "https://{$host}{$path}", '', $headers));
        $json = $response?->json('__type');
        $type = $response instanceof Response ? $response->header('x-amzn-ErrorType').(is_string($json) ? $json : '') : '';

        return match (true) {
            ! $response instanceof Response => [ExternalCheckState::Failed, "Could not reach Amazon SES in {$region}."],
            $response->successful() => $response->json('ProductionAccessEnabled') === false
                ? [ExternalCheckState::Passed, 'Amazon SES accepted the keys. The account is in the sandbox: it sends only to verified addresses.']
                : [ExternalCheckState::Passed, 'Amazon SES accepted the keys.'],
            str_contains($type, 'AccessDenied') => [ExternalCheckState::Passed, 'Amazon SES accepted the keys; they may not read the account (ses:GetAccount), which sending doesn’t need.'],
            in_array($response->status(), [401, 403], true) => [ExternalCheckState::Failed, 'Amazon SES refused the keys. Check the access key and secret.'],
            default => [ExternalCheckState::Failed, "Amazon SES answered {$response->status()}."],
        };
    }

    /**
     * @param  array<string, string>  $rows
     * @return array{ExternalCheckState, string}
     */
    private function smtpServer(#[SensitiveParameter] array $rows): array
    {
        $host = $rows['SMTP_HOST'] ?? '';
        $port = (int) ($rows['SMTP_PORT'] ?? 0);

        try {
            // The guard speaks URLs: the scheme only carries the host and port here.
            $target = $this->guard->check("https://{$host}:{$port}");
        } catch (UnsafeUrl) {
            return [ExternalCheckState::Failed, "{$host} isn’t allowed: it must be reachable on the public internet."];
        }

        $outcome = $this->smtp->probe($target, $port === 465, $rows['SMTP_USERNAME'] ?? '', $rows['SMTP_PASSWORD'] ?? '');

        return match ($outcome) {
            SmtpProbeOutcome::Accepted => [ExternalCheckState::Passed, "{$host} accepted the login. Nothing was sent."],
            SmtpProbeOutcome::Reachable => [ExternalCheckState::Passed, "{$host} answered over TLS. No login to check."],
            SmtpProbeOutcome::Refused => [ExternalCheckState::Failed, "{$host} refused the username or password."],
            SmtpProbeOutcome::Unreachable => [ExternalCheckState::Failed, "Could not reach {$host} on port {$port}."],
            SmtpProbeOutcome::TlsFailed => [ExternalCheckState::Failed, "The TLS handshake with {$host} failed (certificate or protocol)."],
            SmtpProbeOutcome::NoTls => [ExternalCheckState::Failed, "{$host} offers no TLS on port {$port}. Use 465, or a port with STARTTLS."],
            SmtpProbeOutcome::NoAuth => [ExternalCheckState::Failed, "{$host} offers no login launchroom speaks (PLAIN or LOGIN)."],
        };
    }

    private function client(): SafeHttpClient
    {
        return $this->http->withTimeout(10)->withMaxResponseBytes(256 * 1024);
    }

    /**
     * @param  callable(): Response  $request
     */
    private function call(callable $request): ?Response
    {
        try {
            return $request();
        } catch (Throwable) {
            return null;
        }
    }
}
