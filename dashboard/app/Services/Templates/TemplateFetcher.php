<?php

declare(strict_types=1);

namespace App\Services\Templates;

use App\Exceptions\DomainRuleViolation;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Support\Templates\TeamTemplateCheck;
use Throwable;

/**
 * Reads a team's template from an https address (D136, docs/09 R5): only
 * through SafeHttpClient (public addresses, pinned resolution, no proxies),
 * at most 128 KiB, 10 seconds, and redirects only within the same host (a
 * redirect elsewhere is named so the person can paste the final address). A
 * GitHub file page (`github.com/o/r/blob/main/app.yaml`) is read from its
 * raw address. Nothing here parses the file: the caller checks it.
 */
final readonly class TemplateFetcher
{
    private const int MAX_REDIRECTS = 3;

    private const int TIMEOUT_SECONDS = 10;

    public function __construct(
        private SafeHttpClient $http,
        private bool $allowPrivateNetwork = false,
    ) {}

    /**
     * The address launchroom reads: trimmed, `https://` added when missing,
     * GitHub file pages turned into their raw address.
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);

        if ($url !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $url = 'https://'.$url;
        }

        if (preg_match('#^https://(?:www\.)?github\.com/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/(?:blob|raw)/(.+)$#', $url, $m) === 1) {
            return "https://raw.githubusercontent.com/{$m[1]}/{$m[2]}/{$m[3]}";
        }

        return $url;
    }

    /**
     * @return array{url: string, content: string}
     *
     * @throws DomainRuleViolation on the `url` field, in one sentence
     */
    public function fetch(string $url): array
    {
        $url = self::normalize($url);

        if (strlen($url) > 2048 || preg_match('#^https://[^/@\s]+(?:/\S*)?$#iD', $url) !== 1) {
            if (! $this->allowPrivateNetwork || preg_match('#^http://[^/@\s]+(?:/\S*)?$#iD', $url) !== 1) {
                throw DomainRuleViolation::on('url', 'Enter an https address of a .yaml file, like a raw GitHub file.');
            }
        }

        $client = ($this->allowPrivateNetwork ? $this->http->withPrivateNetwork() : $this->http)
            ->withTimeout(self::TIMEOUT_SECONDS)
            ->withMaxResponseBytes(TeamTemplateCheck::MAX_BYTES);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $current = $url;

        for ($hop = 0; ; $hop++) {
            try {
                $response = $client->get($current, [], ['Accept' => 'text/yaml, text/plain, */*']);
            } catch (UnsafeUrl) {
                throw DomainRuleViolation::on('url', 'launchroom only reads templates from public https addresses.');
            } catch (ResponseTooLarge) {
                throw DomainRuleViolation::on('url', 'The file is larger than '.intdiv(TeamTemplateCheck::MAX_BYTES, 1024).' KB.');
            } catch (Throwable) {
                throw DomainRuleViolation::on('url', "launchroom couldn’t reach {$host}. Check the address and try again.");
            }

            if (! $response->redirect()) {
                break;
            }

            $location = $response->header('Location');
            $next = $location === '' ? null : $this->resolve($current, $location);
            $nextHost = $next === null ? null : parse_url($next, PHP_URL_HOST);

            if ($next === null || $nextHost !== $host || $hop + 1 >= self::MAX_REDIRECTS) {
                throw DomainRuleViolation::on('url', is_string($nextHost) && $nextHost !== $host
                    ? "This address forwards to {$nextHost}. Paste the file’s final address instead."
                    : 'This address keeps forwarding. Paste the file’s final address instead.');
            }

            $current = $next;
        }

        if ($response->status() === 404) {
            throw DomainRuleViolation::on('url', "There is no file at this address ({$host} answered 404).");
        }

        if (! $response->successful()) {
            throw DomainRuleViolation::on('url', "{$host} answered {$response->status()} instead of the file.");
        }

        $content = $response->body();

        if (preg_match('/^\s*<(?:!doctype|html|\?xml|head|body)/i', $content) === 1) {
            throw DomainRuleViolation::on('url', 'This address returns a web page, not a YAML file. Use the raw file’s address.');
        }

        return ['url' => $url, 'content' => $content];
    }

    /**
     * An absolute https URL for a Location header, or null.
     */
    private function resolve(string $base, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        if (str_starts_with($location, '/') && ! str_starts_with($location, '//')) {
            $scheme = (string) parse_url($base, PHP_URL_SCHEME);
            $host = (string) parse_url($base, PHP_URL_HOST);
            $port = parse_url($base, PHP_URL_PORT);

            return "{$scheme}://{$host}".(is_int($port) ? ":{$port}" : '').$location;
        }

        return null;
    }
}
