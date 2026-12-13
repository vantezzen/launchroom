<?php

declare(strict_types=1);

namespace App\Services\Buckets;

use App\Exceptions\DomainRuleViolation;
use App\Services\Backups\EndpointGuard;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Support\S3\S3Location;
use App\Support\S3\SigV4;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use Throwable;

/**
 * The read-only check before a Bucket service's files may live at a
 * provider (D150): every bucket at the provider must list with the keys
 * (ListObjectsV2, one key), through the address guard and SafeHttpClient
 * (docs/09 R5): https and public addresses only, unless an instance owner
 * allowed a private network. Nothing is written. Errors name the field to
 * fix and never echo a key.
 */
final readonly class ExternalBucketCheck
{
    public function __construct(
        private EndpointGuard $guard,
        private SafeHttpClient $http,
    ) {}

    /**
     * Normalises and checks the endpoint, then lists each bucket.
     *
     * @param  list<string>  $buckets  the buckets at the provider
     * @return string the normalised endpoint
     *
     * @throws DomainRuleViolation naming the field to fix
     */
    public function check(
        string $endpoint,
        string $region,
        bool $pathStyle,
        array $buckets,
        #[SensitiveParameter] string $accessKeyId,
        #[SensitiveParameter] string $secretAccessKey,
        bool $allowPrivateNetwork = false,
    ): string {
        $endpoint = $this->guard->check($endpoint, $allowPrivateNetwork);

        foreach ($buckets as $bucket) {
            $response = $this->list($endpoint, $region, $pathStyle, $bucket, $accessKeyId, $secretAccessKey, $allowPrivateNetwork);

            if ($response->successful()) {
                continue;
            }

            throw $this->failure($response, $bucket);
        }

        return $endpoint;
    }

    private function list(string $endpoint, string $region, bool $pathStyle, string $bucket, #[SensitiveParameter] string $accessKeyId, #[SensitiveParameter] string $secretAccessKey, bool $allowPrivateNetwork): Response
    {
        $parts = parse_url($endpoint);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? 'https') : 'https';
        $host = is_array($parts) ? strtolower($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '') : '';

        // Virtual-host style puts the bucket in the host name; dotted names
        // break the provider's TLS wildcard, so those always go in the path.
        $virtual = ! $pathStyle && ! str_contains($bucket, '.');
        $requestHost = $virtual ? "{$bucket}.{$host}" : $host;
        $path = $virtual ? '/' : "/{$bucket}";
        $query = ['list-type' => '2', 'max-keys' => '1'];

        $headers = SigV4::sign('GET', $requestHost, $path, $query, [], hash('sha256', ''), S3Location::regionOrDefault($region), $accessKeyId, $secretAccessKey, CarbonImmutable::now());
        $url = "{$scheme}://{$requestHost}".SigV4::canonicalPath($path).'?'.SigV4::canonicalQuery($query);
        $http = ($allowPrivateNetwork ? $this->http->withPrivateNetwork() : $this->http)->withTimeout(15)->withMaxResponseBytes(256 * 1024);

        try {
            return $http->sendRaw('GET', $url, '', $headers);
        } catch (UnsafeUrl) {
            throw DomainRuleViolation::on('endpoint', $allowPrivateNetwork
                ? 'This endpoint is not allowed.'
                : 'This endpoint is not allowed: it must be https and reachable on the public internet.');
        } catch (ResponseTooLarge) {
            throw DomainRuleViolation::on('endpoint', 'The provider answered with an unexpectedly large response.');
        } catch (Throwable) {
            throw DomainRuleViolation::on('endpoint', "Could not reach {$requestHost}.");
        }
    }

    private function failure(Response $response, string $bucket): DomainRuleViolation
    {
        $code = preg_match('#<Code>([A-Za-z]{1,64})</Code>#', $response->body(), $m) === 1 ? $m[1] : null;

        return match (true) {
            $code === 'NoSuchBucket' || $response->status() === 404 => DomainRuleViolation::on('buckets', "The bucket {$bucket} doesn’t exist at this provider. Create it there first."),
            in_array($code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch'], true) => DomainRuleViolation::on('accessKeyId', 'The provider refused these keys. Check the access key and secret.'),
            $code === 'AuthorizationHeaderMalformed' || $code === 'IllegalLocationConstraintException' => DomainRuleViolation::on('region', 'The provider expects another region for this bucket.'),
            $response->status() === 401 || $response->status() === 403 => DomainRuleViolation::on('accessKeyId', "These keys can’t list {$bucket}. Give them read and write access to it."),
            $response->status() === 301 || $response->status() === 307 => DomainRuleViolation::on('region', "{$bucket} is in another region at this provider."),
            default => DomainRuleViolation::on('endpoint', "The provider answered {$response->status()}".($code === null ? '.' : " ({$code}).")),
        };
    }
}
