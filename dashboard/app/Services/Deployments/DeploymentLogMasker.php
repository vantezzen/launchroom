<?php

declare(strict_types=1);

namespace App\Services\Deployments;

use App\Models\Deployment;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Variables\SpecVariableResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * Defence in depth for shipped logs (docs/09 R16, review M2): before a log
 * line of a deployment (its tasks, the deployment itself, its workloads) is
 * stored, the values of the deployment's secrets, and of config variables
 * that embed one, are replaced by `***`, in the same forms the daemon masks
 * (raw, base64, URL-escaped) plus the password of URL values (DSNs). Viewers
 * read deployment logs without the reveal permission.
 *
 * Plaintext lives in memory for one log batch only (this object is bound
 * per request/job and never serialized). Only the names of the secret
 * variables are cached.
 */
final class DeploymentLogMasker
{
    public const string MASK = '***';

    /** Shorter values (e.g. "1", "true") would mangle every log line. */
    private const int MIN_LENGTH = 4;

    private const int KEYS_CACHE_MINUTES = 60;

    /** @var array<int, array<string, string>> deployment id => replacement pairs */
    private array $pairs = [];

    public function __construct(
        private readonly ProjectKeyring $keyring,
        private readonly SpecVariableResolver $resolver,
    ) {}

    public function mask(int $deploymentId, string $text): string
    {
        if (! isset($this->pairs[$deploymentId])) {
            $this->load([$deploymentId]);
        }

        $pairs = $this->pairs[$deploymentId];

        return $pairs === [] ? $text : strtr($text, $pairs);
    }

    /**
     * Reads the secrets of every deployment a batch masks at once.
     *
     * @param  list<int>  $deploymentIds
     */
    public function load(array $deploymentIds): void
    {
        $missing = array_values(array_diff(array_unique($deploymentIds), array_keys($this->pairs)));

        if ($missing === []) {
            return;
        }

        $deployments = Deployment::query()
            ->with(['environment:id,project_id', 'environment.project'])
            ->select(['id', 'public_id', 'environment_id', 'service_instance_id', 'revision_id', 'env_snapshot'])
            ->selectRaw("jsonb_path_query_array(plan, '$.summary.generatedSecrets[*].name') AS generated_names")
            ->findMany($missing)
            ->keyBy('id');

        foreach ($missing as $id) {
            $deployment = $deployments->get($id);
            $this->pairs[$id] = $deployment instanceof Deployment ? $this->pairsOf($deployment) : [];
        }
    }

    /**
     * @return array<string, string>
     */
    private function pairsOf(Deployment $deployment): array
    {
        if ($deployment->revision_id === null || $deployment->env_snapshot === null) {
            return [];
        }

        // Secrets generated for this deployment (GenerateDeclaredSecrets) are in
        // its env but only in a newer revision than its own.
        $generated = $deployment->getAttribute('generated_names');
        $generated = is_string($generated) ? json_decode($generated, true) : [];
        $keys = array_unique([...$this->secretKeys($deployment), ...array_filter(is_array($generated) ? $generated : [], is_string(...))]);

        if ($keys === []) {
            return [];
        }

        try {
            $env = $this->keyring->decryptSnapshot($deployment->environment->project, $deployment->public_id, $deployment->env_snapshot);
        } catch (Throwable $e) {
            Log::warning('Deployment logs stored without dashboard-side masking: the env snapshot could not be decrypted.', ['deployment' => $deployment->public_id, 'error' => $e::class]);

            return [];
        }

        $values = [];

        foreach ($keys as $key) {
            if (isset($env[$key])) {
                $values[] = $env[$key];
            }
        }

        return self::pairs($values);
    }

    /**
     * The names of the variables whose values are masked. Finding them means
     * reading the whole revision, most of what masking a log batch costs, and
     * a revision never changes: the names (never a value) are cached. Not for
     * previews that share services: those depend on what their base
     * environment runs now.
     *
     * @return list<string>
     */
    private function secretKeys(Deployment $deployment): array
    {
        $cacheKey = "launchroom:logs:secret-keys:{$deployment->id}:{$deployment->revision_id}";
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return array_values(array_filter($cached, is_string(...)));
        }

        $deployment->load(['serviceInstance.service', 'revision']);
        $spec = $deployment->revision?->spec;
        $service = $spec?->service($deployment->serviceInstance->service->public_id);

        if ($spec === null || $service === null) {
            return [];
        }

        $keys = $this->resolver->taint($deployment->environment->project, $spec)->taintedKeys($service->slug);

        if ($spec->sharedServices === []) {
            Cache::put($cacheKey, $keys, now()->addMinutes(self::KEYS_CACHE_MINUTES));
        }

        return $keys;
    }

    /**
     * @param  list<string>  $values
     * @return array<string, string>
     */
    public static function pairs(#[SensitiveParameter] array $values): array
    {
        $pairs = [];
        $add = static function (string $form) use (&$pairs): void {
            if (strlen($form) >= self::MIN_LENGTH) {
                $pairs[$form] = self::MASK;
            }
        };

        foreach ($values as $value) {
            if (strlen($value) < self::MIN_LENGTH) {
                continue;
            }

            $add($value);
            $base64 = base64_encode($value);
            $add($base64);
            $add(rtrim($base64, '='));
            $add(strtr($base64, '+/', '-_'));
            $add(rtrim(strtr($base64, '+/', '-_'), '='));
            $add(urlencode($value));
            $add(rawurlencode($value));

            $password = parse_url($value, PHP_URL_PASS);

            if (is_string($password)) {
                $add($password);
                $add(rawurldecode($password));
            }

            foreach (explode("\n", $value) as $line) {
                if (strlen(trim($line)) >= 16) {
                    $add(trim($line));
                }
            }
        }

        return $pairs;
    }
}
