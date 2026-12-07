<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Support\Imports\SourceConnection;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

/**
 * GET requests to a self-hosted panel (Dokploy, Coolify) at the address the
 * user entered (docs/25 §2, R5): SafeHttpClient with the owner-only
 * private-network override when the source has it, no redirects, bounded
 * responses and timeouts. Transport problems become SourceReaderFailed with
 * a sentence that names the panel, never the address's answer.
 */
final readonly class PanelClient
{
    public const int TIMEOUT_SECONDS = 20;

    public function __construct(
        private SafeHttpClient $http,
    ) {}

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers
     *
     * @throws SourceReaderFailed unreachable address, a redirect or an oversized answer
     */
    public function get(SourceConnection $connection, string $path, array $query, #[SensitiveParameter] array $headers, string $label): Response
    {
        return $this->send($connection, $label, static fn (SafeHttpClient $client, string $base): Response => $client->get($base.$path, $query, [...$headers, 'Accept' => 'application/json']));
    }

    /**
     * A JSON POST that reads nothing on the panel's side but a sign-in
     * (CapRover's `/api/v2/login`): never a change at the source.
     *
     * @param  array<string, mixed>  $json
     * @param  array<string, string>  $headers
     *
     * @throws SourceReaderFailed unreachable address, a redirect or an oversized answer
     */
    public function signIn(SourceConnection $connection, string $path, #[SensitiveParameter] array $json, array $headers, string $label): Response
    {
        return $this->send($connection, $label, static fn (SafeHttpClient $client, string $base): Response => $client->postJson($base.$path, $json, [...$headers, 'Accept' => 'application/json']));
    }

    /**
     * @param  Closure(SafeHttpClient, string): Response  $request
     *
     * @throws SourceReaderFailed
     */
    private function send(SourceConnection $connection, string $label, Closure $request): Response
    {
        $base = rtrim((string) $connection->baseUrl, '/');

        if ($base === '') {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, "Enter the address of your {$label} panel.");
        }

        $client = ($connection->allowPrivateNetwork ? $this->http->withPrivateNetwork() : $this->http)->withTimeout(self::TIMEOUT_SECONDS);

        try {
            $response = $request($client, $base);
        } catch (UnsafeUrl|ConnectionException $e) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, match (true) {
                $e instanceof ConnectionException => "{$label} didn’t answer at this address. Check the address and that the panel is running.",
                $connection->allowPrivateNetwork => "launchroom can’t reach {$label} at this address.",
                default => "launchroom can’t reach {$label} at this address. A panel on a private network needs https, or an instance owner allowing the private network.",
            });
        } catch (ResponseTooLarge) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "{$label} sent an answer larger than launchroom reads.");
        }

        if ($response->redirect()) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "{$label} answered with a redirect. Enter the panel’s final address, including https.");
        }

        return $response;
    }
}
