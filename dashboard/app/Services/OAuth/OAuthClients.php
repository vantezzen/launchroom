<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Exceptions\OAuthError;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Support\OAuth\OAuthClient;
use App\Support\OAuth\RedirectUri;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;

/**
 * The apps that may ask for access (docs/16 §7.7), both without a table:
 *
 * - a client id that is an https URL names the app's metadata document,
 *   fetched through SafeHttpClient;
 * - an app that registered itself (RFC 7591) got its registration back as
 *   its client id, signed with the app key. There is nothing to prune and
 *   nothing an anonymous caller could fill the database with.
 *
 * Neither proves who is asking: the person decides on the consent page.
 */
final readonly class OAuthClients
{
    public const int MAX_REDIRECT_URIS = 10;

    private const int MAX_NAME = 80;

    /** All redirect URIs of a registration together: the client id travels in URLs. */
    private const int MAX_REDIRECT_BYTES = 1500;

    private const int CACHE_SECONDS = 3600;

    public function __construct(
        private SafeHttpClient $http,
        private Repository $cache,
    ) {}

    /**
     * @param  list<string>  $redirectUris
     */
    public function register(?string $name, array $redirectUris): OAuthClient
    {
        if ($redirectUris === [] || count($redirectUris) > self::MAX_REDIRECT_URIS
            || strlen(implode('', $redirectUris)) > self::MAX_REDIRECT_BYTES
            || ! array_all($redirectUris, RedirectUri::isAllowed(...))) {
            throw new OAuthError('invalid_redirect_uri', 'redirect_uris needs 1 to 10 https, loopback http or app URLs.');
        }

        $name = $this->displayName($name) ?? 'An AI app';
        $payload = $this->encode(json_encode(['n' => $name, 'r' => $redirectUris], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return new OAuthClient($payload.'.'.$this->signature($payload), $name, $redirectUris);
    }

    /**
     * @throws OAuthError
     */
    public function get(string $id): OAuthClient
    {
        return (str_starts_with($id, 'https://') ? $this->published($id) : $this->registered($id))
            ?? throw new OAuthError('invalid_client', 'launchroom doesn\'t know this app. Remove it in your AI app, then add it again.', 401);
    }

    private function registered(string $id): ?OAuthClient
    {
        [$payload, $signature] = [...explode('.', $id, 2), ''];

        if (! hash_equals($this->signature($payload), $signature)) {
            return null;
        }

        $stored = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        $redirectUris = $this->strings(is_array($stored) ? $stored['r'] ?? null : null);

        return $redirectUris === [] || ! is_array($stored) || ! is_string($stored['n'] ?? null)
            ? null
            : new OAuthClient($id, $stored['n'], $redirectUris);
    }

    private function published(string $url): ?OAuthClient
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host']) || strlen($url) > RedirectUri::MAX_LENGTH || ! RedirectUri::isAllowed($url)
            || in_array($parts['path'] ?? '/', ['', '/'], true) || preg_match('#/\.{1,2}(/|$)#', $parts['path']) === 1) {
            return null;
        }

        $key = 'oauth:client:'.hash('sha256', $url);
        $document = $this->cache->get($key);

        if (! is_array($document)) {
            $document = $this->fetch($url);
            $this->cache->put($key, $document, self::CACHE_SECONDS);
        }

        $redirectUris = $this->strings($document['redirect_uris'] ?? null);
        $name = $this->displayName($document['client_name'] ?? null);

        // The document must name its own URL, or any JSON file with
        // redirect URIs in it could pose as an app.
        return ($document['client_id'] ?? null) !== $url || $redirectUris === [] || $name === null
            ? null
            : new OAuthClient($url, $name, $redirectUris, strtolower($parts['host']));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function fetch(string $url): array
    {
        try {
            $response = $this->http->withTimeout(5)->withMaxResponseBytes(64 * 1024)->get($url, headers: ['Accept' => 'application/json']);
        } catch (ConnectionException|UnsafeUrl|ResponseTooLarge) {
            throw new OAuthError('invalid_client', 'launchroom couldn\'t load what this app says about itself from '.parse_url($url, PHP_URL_HOST).'. Try again in a moment.');
        }

        $document = $response->successful() ? $response->json() : null;

        return is_array($document) ? $document : throw new OAuthError('invalid_client', 'launchroom got no usable answer about this app from '.parse_url($url, PHP_URL_HOST).'. Try again in a moment.');
    }

    /**
     * One line of plain text: no control, bidirectional or other invisible
     * characters that could make the consent page read differently.
     */
    private function displayName(mixed $name): ?string
    {
        if (! is_string($name) || ! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Zl}\p{Zp}]+/u', ' ', $name)));

        return $name === '' ? null : mb_substr($name, 0, self::MAX_NAME);
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private function signature(string $payload): string
    {
        $key = hash_hmac('sha256', 'launchroom:oauth-client:v1', config()->string('app.key'));

        return $this->encode(hash_hmac('sha256', $payload, $key, true));
    }

    private function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
