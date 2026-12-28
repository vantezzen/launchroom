<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\Mail\MailProvider;
use App\Exceptions\DecryptionFailed;
use App\Exceptions\DomainRuleViolation;
use App\Models\Mail\MailSettings;
use App\Services\Crypto\SealedColumns;
use App\Services\Http\SafeHttpClient;
use App\Services\Http\UrlGuard;
use App\Support\External\ExternalPresetVariables;
use App\Support\Origin;
use App\Support\Protocol\Grammar;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * How this launchroom sends mail (D175): the provider chosen in Settings →
 * Email, else the `MAIL_*` values in `.env`. Opens the sealed keys only
 * while a mail is sent or the servers' fallback notice is rendered.
 */
final readonly class InstanceMail
{
    public function __construct(
        private SealedColumns $sealed,
        private ExternalPresetVariables $variables,
        private SafeHttpClient $http,
        private UrlGuard $guard,
    ) {}

    /**
     * Every field of the provider, key => plaintext.
     *
     * @return array<string, string>
     *
     * @throws DecryptionFailed
     */
    public function values(MailSettings $settings): array
    {
        return [
            ...$settings->settings,
            ...($settings->secrets === null ? [] : $this->sealed->revealJson($settings, 'secrets')),
            ExternalPresetVariables::FROM => $settings->from_address,
        ];
    }

    /**
     * The rows the preset derives from the fields (SMTP host, port, login), key => value.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     *
     * @throws DomainRuleViolation when a field isn't usable; it names the field
     */
    public function rows(MailProvider $provider, #[SensitiveParameter] array $values): array
    {
        return array_map(static fn (array $row): string => $row[0], $this->variables->rows($provider->source(), $values));
    }

    public function transport(MailSettings $settings): TransportInterface
    {
        try {
            $values = $this->values($settings);
        } catch (DecryptionFailed) {
            throw new MailNotSent('The saved email key could not be decrypted. Enter it again in Settings → Email.');
        }

        if ($settings->provider->usesApi()) {
            return new ProviderApiTransport($settings->provider, $values, $this->http);
        }

        return new GuardedSmtpTransport(
            $this->guard,
            $values['SMTP_HOST'] ?? '',
            (int) ($values['SMTP_PORT'] ?? 0),
            $values['SMTP_USERNAME'] ?? '',
            $values['SMTP_PASSWORD'] ?? '',
            Origin::host(config()->string('app.url')) ?? 'localhost',
        );
    }

    /**
     * One sentence for people about a mail that failed, whichever way it went out.
     */
    public static function explain(Throwable $e): string
    {
        if ($e instanceof MailNotSent) {
            return $e->getMessage();
        }

        $host = config('mail.mailers.smtp.host');
        $port = config('mail.mailers.smtp.port');

        if ($e instanceof TransportExceptionInterface && config('mail.default') === 'smtp' && is_string($host) && is_numeric($port)) {
            return MailNotSent::overSmtp($e, $host, (int) $port, array_filter([config('mail.mailers.smtp.username'), config('mail.mailers.smtp.password')], is_string(...)))->getMessage();
        }

        return 'The mail could not be sent. Check the email settings.';
    }

    /**
     * The SMTP login the servers use for the fallback notice while the
     * dashboard is down (D90). launchroomd only speaks SMTP, and each
     * provider here offers it with the same key. Null: mail doesn't go out
     * through SMTP to a DNS name with a password.
     *
     * @return array{host: string, port: int, from: string, username: string, password: string}|null
     */
    public function relay(): ?array
    {
        $settings = MailSettings::active();

        if ($settings instanceof MailSettings) {
            try {
                $rows = $this->rows($settings->provider, $this->values($settings));
            } catch (DecryptionFailed|DomainRuleViolation) {
                return null;
            }

            return $this->usable($rows['SMTP_HOST'] ?? '', $settings->provider->relayPort() ?? (int) ($rows['SMTP_PORT'] ?? 0), $settings->from_address, $rows['SMTP_USERNAME'] ?? '', $rows['SMTP_PASSWORD'] ?? '');
        }

        $mailer = config('mail.default');
        $smtp = is_string($mailer) ? config("mail.mailers.{$mailer}") : null;

        if (! is_array($smtp) || ($smtp['transport'] ?? null) !== 'smtp') {
            return null;
        }

        $string = static fn (mixed $value): string => is_string($value) ? $value : '';

        return $this->usable(
            strtolower($string($smtp['host'] ?? null)),
            is_numeric($smtp['port'] ?? null) ? (int) $smtp['port'] : 0,
            $string(config('mail.from.address')),
            $string($smtp['username'] ?? null),
            $string($smtp['password'] ?? null),
        );
    }

    /**
     * @return array{host: string, port: int, from: string, username: string, password: string}|null
     */
    private function usable(string $host, int $port, string $from, string $username, #[SensitiveParameter] string $password): ?array
    {
        if (preg_match(Grammar::HOSTNAME, $host) !== 1 || $port < 1 || $port > 65535 || $password === '' || preg_match(Grammar::EMAIL, $from) !== 1) {
            return null;
        }

        return ['host' => $host, 'port' => $port, 'from' => $from, 'username' => $username, 'password' => $password];
    }
}
