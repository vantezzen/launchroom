<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\CapRover;

use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\PanelClient;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use JsonException;
use SensitiveParameter;

/**
 * CapRover's API (docs/notes/2026-12-imports/03 §3): what its dashboard and
 * CLI call under `<panel>/api/v2`, with the session in `x-captain-auth` and
 * the namespace `captain`. Every answer is HTTP 200 with
 * `{status, description, data}`; status 100 is success. launchroom signs in
 * once (`POST /login`) and only reads after that.
 */
final readonly class CapRoverApi
{
    public const string LABEL = 'CapRover';

    private const int OK = 100;

    private const int NOT_AUTHORIZED = 1102;

    private const int WRONG_PASSWORD = 1105;

    private const int TOKEN_INVALID = 1106;

    private const int BACK_OFF = 1113;

    private const int OTP_REQUIRED = 1114;

    public function __construct(
        private PanelClient $panel,
    ) {}

    /**
     * Signs in with the dashboard password (and a two-factor code) and
     * returns the session token. CapRover's sessions last 480 hours.
     *
     * @throws SourceReaderFailed
     */
    public function login(SourceConnection $connection, #[SensitiveParameter] ?string $code): string
    {
        $body = ['password' => $connection->token];

        if ($code !== null) {
            $body['otpToken'] = $code;
        }

        $answer = $this->decode($this->panel->signIn($connection, '/api/v2/login', $body, ['x-namespace' => 'captain'], self::LABEL), signIn: true);
        $token = is_array($answer['data'] ?? null) ? ($answer['data']['token'] ?? null) : null;

        return is_string($token) && $token !== '' ? $token : throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'CapRover signed in but sent no session. Check that it runs version 1.10 or newer.');
    }

    /**
     * The `data` of a read, or null when this CapRover doesn't have the
     * route (`$optional`, older versions).
     *
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, bool $optional = false): ?array
    {
        $response = $this->panel->get($connection, '/api/v2'.$path, [], ['x-captain-auth' => $connection->token, 'x-namespace' => 'captain'], self::LABEL);

        if ($optional && $response->status() === 404) {
            return null;
        }

        $data = $this->decode($response)['data'] ?? null;

        return is_array($data) ? $data : ($optional ? null : throw $this->shape());
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function decode(Response $response, bool $signIn = false): array
    {
        if ($response->status() === 429) {
            throw SourceReaderFailed::rateLimited('CapRover asked launchroom to slow down. Reading continues shortly.', CarbonImmutable::now()->addMinute());
        }

        if (! $response->successful()) {
            throw $response->status() === 404
                ? new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'No CapRover API answered at this address. Enter the address you open the CapRover dashboard at, like https://captain.example.com.')
                : new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "CapRover answered with an error (HTTP {$response->status()}). Check that it runs a current version.");
        }

        try {
            $answer = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->shape();
        }

        if (! is_array($answer) || ! is_int($answer['status'] ?? null)) {
            throw $this->shape();
        }

        return match ($answer['status']) {
            self::OK => $answer,
            self::WRONG_PASSWORD => throw new SourceReaderFailed(SourceFailureReason::Unauthorized, 'CapRover didn’t accept this password. Use the password you sign in to the CapRover dashboard with.'),
            self::OTP_REQUIRED => throw new SourceReaderFailed(SourceFailureReason::Unauthorized, 'Two-factor authentication is on for this CapRover. Enter the current code from your authenticator app too.'),
            self::BACK_OFF => throw SourceReaderFailed::rateLimited('CapRover is pausing sign-ins after several wrong passwords. Wait 30 seconds and try again.', CarbonImmutable::now()->addSeconds(30)),
            self::NOT_AUTHORIZED, self::TOKEN_INVALID => throw new SourceReaderFailed(SourceFailureReason::Unauthorized, $signIn
                ? 'CapRover didn’t accept this password or code.'
                : 'CapRover’s session for launchroom ended (sessions last 20 days, and a new password ends them). Reconnect with the dashboard password.'),
            default => throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'CapRover answered a read with an error. Check that it runs a current version.'),
        };
    }

    private function shape(): SourceReaderFailed
    {
        return new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like CapRover’s API. Enter the address you open the CapRover dashboard at.');
    }
}
