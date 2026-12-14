<?php

declare(strict_types=1);

namespace App\Support\Blueprints;

use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintDomain;
use App\Data\Blueprints\BlueprintScaling;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Forms\NumberRangeData;
use App\Data\Services\BucketSource;
use App\Data\Services\CronRequest;
use App\Data\Services\DeploySettings;
use App\Data\Services\ExternalSource;
use App\Data\Services\HealthcheckSettings;
use App\Data\Services\ScalingSettings;
use App\Data\Services\ScheduleSettings;
use App\Enums\ServiceKind;
use App\Enums\WorkloadCapability;
use App\Exceptions\DomainRuleViolation;
use App\Support\Connections\ProvidedVariables;
use App\Support\Cron\CronGrammar;
use App\Support\Cron\CronRequestRules;
use App\Support\Git\GitRef;
use App\Support\Hostname;
use App\Support\Images\ImageReference;
use App\Support\Ingress\RouteRules;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use App\Support\PublicId;
use App\Support\Security\FirewallExceptionRules;
use App\Support\Services\ConfigFileRules;
use App\Support\Services\VolumeMountRules;
use App\Support\Slug;
use App\Support\Variables\GeneratedValues;
use App\Support\Variables\VariableKey;
use App\Support\Variables\VariableReferences;

/**
 * The rules every ProjectBlueprint passes before it is applied (docs/17
 * §1). Pure; the Actions it feeds check again (slugs, volumes, variables),
 * so this is the early, complete answer rather than the only guard.
 */
final class BlueprintValidator
{
    public const int MAX_SERVICES = 50;

    /** The same cap as launchroom.json's (docs/18 §3). */
    public const int MAX_DOMAINS = 20;

    /**
     * @return list<string> one sentence per problem; empty when valid
     */
    public static function errors(ProjectBlueprint $blueprint): array
    {
        $errors = [];

        if ($blueprint->version !== ProjectBlueprint::VERSION) {
            $errors[] = "Unknown blueprint version {$blueprint->version}.";
        }

        if (trim($blueprint->name) === '' || mb_strlen($blueprint->name) > 100) {
            $errors[] = 'The name must be 1 to 100 characters.';
        }

        if ($blueprint->services === [] || count($blueprint->services) > self::MAX_SERVICES) {
            $errors[] = 'A blueprint has 1 to '.self::MAX_SERVICES.' services.';
        }

        /** @var array<string, BlueprintService> $byKey */
        $byKey = [];

        foreach ($blueprint->services as $service) {
            if (! Slug::isValid($service->key) || in_array($service->key, Slug::RESERVED, true)) {
                $errors[] = "“{$service->key}” isn’t a valid service key.";
            }

            if (isset($byKey[$service->key])) {
                $errors[] = "The key {$service->key} is used twice.";
            }

            $byKey[$service->key] = $service;
        }

        $shared = [];
        $sharedTargets = [];
        $hostnames = [];

        foreach ($blueprint->sharedVariables as $variable) {
            $errors = [...$errors, ...self::variable($variable, 'shared')];

            if (isset($sharedTargets[$variable->key][(int) $variable->previews])) {
                $errors[] = "The shared variable {$variable->key} is defined twice.";
            }

            $shared[$variable->key] = true;
            $sharedTargets[$variable->key][(int) $variable->previews] = true;
        }

        foreach ($blueprint->services as $service) {
            $errors = [...$errors, ...self::service($service, $byKey, $shared)];

            foreach ($service->allDomains() as $domain) {
                if (isset($hostnames[$domain->hostname])) {
                    $errors[] = "{$domain->hostname} is added twice.";
                }

                $hostnames[$domain->hostname] = true;
            }
        }

        return array_values(array_unique($errors));
    }

    private static function externalUsable(ExternalSource $source): bool
    {
        try {
            $source->assertUsable();
        } catch (DomainRuleViolation) {
            return false;
        }

        return true;
    }

    public static function isValid(ProjectBlueprint $blueprint): bool
    {
        return self::errors($blueprint) === [];
    }

    /**
     * @param  array<string, BlueprintService>  $byKey
     * @param  array<string, true>  $shared
     * @return list<string>
     */
    private static function service(BlueprintService $service, array $byKey, array $shared): array
    {
        $errors = [];
        $key = $service->key;
        $web = $service->kind->isWeb();

        if (trim($service->name) === '' || mb_strlen($service->name) > 63) {
            $errors[] = "{$key}: the name must be 1 to 63 characters.";
        }

        $sources = array_filter([$service->image !== null, $service->build instanceof BlueprintBuild, $service->database instanceof BlueprintDatabase]);

        $kindOk = match ($service->kind) {
            ServiceKind::Image => $service->image !== null && count($sources) === 1 && ImageReference::tryParse($service->image) instanceof ImageReference,
            ServiceKind::App => $service->build instanceof BlueprintBuild && count($sources) === 1,
            ServiceKind::Database => $service->database instanceof BlueprintDatabase && count($sources) === 1,
            ServiceKind::Bucket => $sources === [] && $service->buckets !== [] && count($service->buckets) <= BucketSource::MAX_BUCKETS,
            ServiceKind::External => $sources === [] && $service->external instanceof ExternalSource && self::externalUsable($service->external),
            // A request-path cron (D139) requests a path instead of running a command.
            ServiceKind::Worker, ServiceKind::Cron => $sources === [] && $service->parent !== null && ($parentKind = ($byKey[$service->parent] ?? null)?->kind) instanceof ServiceKind && $service->kind->acceptsParent($parentKind)
                && ($service->startCommand !== null || $service->schedule?->request instanceof CronRequest)
                && ($service->kind === ServiceKind::Cron) === $service->schedule instanceof ScheduleSettings,
        };

        if (! $kindOk) {
            $errors[] = "{$key}: a {$service->kind->value} service needs ".match ($service->kind) {
                ServiceKind::Image => 'a valid image and nothing else',
                ServiceKind::App => 'a build and nothing else',
                ServiceKind::Database => 'a database engine and nothing else',
                ServiceKind::Bucket => 'one to '.BucketSource::MAX_BUCKETS.' buckets and nothing else',
                ServiceKind::External => 'a preset and nothing else',
                ServiceKind::Worker => 'an app as its parent and a start command, and no schedule',
                ServiceKind::Cron => 'an app or image service as its parent, a schedule and a start command or a path to request',
            }.'.';
        }

        if ($service->schedule instanceof ScheduleSettings) {
            $errors = [...$errors, ...self::schedule($service->schedule, $key)];
        }

        if ($service->build instanceof BlueprintBuild) {
            $errors = [...$errors, ...self::build($service->build, $key)];
        }

        if ($service->allDomains() !== [] && ! $web) {
            $errors[] = "{$key}: only app and image services have domains.";
        }

        if (count($service->allDomains()) > self::MAX_DOMAINS) {
            $errors[] = "{$key}: a service has at most ".self::MAX_DOMAINS.' domains.';
        }

        $own = array_map(static fn (BlueprintDomain $domain): string => $domain->hostname, $service->allDomains());

        foreach ($service->allDomains() as $domain) {
            if (! Hostname::isValid($domain->hostname) || Hostname::isLocal($domain->hostname)) {
                $errors[] = "{$key}: “{$domain->hostname}” isn’t a valid domain.";
            }

            if ($domain->redirectTo !== null && ($domain->www || $domain->redirectTo === $domain->hostname || ! in_array($domain->redirectTo, $own, true))) {
                $errors[] = "{$key}: {$domain->hostname} can only redirect to another domain of the same service.";
            }

            if ($domain->www && (str_starts_with($domain->hostname, 'www.') || in_array('www.'.$domain->hostname, $own, true))) {
                $errors[] = "{$key}: {$domain->hostname} gets its www redirect only once.";
            }

            // D127: response headers on a domain that serves the service, by the route grammar.
            if ($domain->headers !== [] && ($domain->redirectTo !== null || count($domain->headers) > Limits::ROUTE_HEADERS
                || array_any(array_keys($domain->headers), static fn (int|string $name): bool => RouteRules::headerName((string) $name) === null)
                || array_any($domain->headers, static fn (string $value): bool => RouteRules::headerValue($value) === null))) {
                $errors[] = "{$key}: the response headers of {$domain->hostname} need valid names and values (at most ".Limits::ROUTE_HEADERS.', none on a redirect).';
            }
        }

        if ($service->port !== null && (! $web || $service->port < 1 || $service->port > 65535)) {
            $errors[] = "{$key}: only app and image services have a port (1–65535).";
        }

        if ($service->public && ! $web) {
            $errors[] = "{$key}: only app and image services can be public.";
        }

        foreach (['entrypoint' => $service->entrypoint, 'start command' => $service->startCommand, 'release command' => $service->releaseCommand] as $label => $argv) {
            if ($argv !== null && ($argv === [] || count($argv) > 256 || array_any($argv, static fn (string $word): bool => strlen($word) > 4096 || str_contains($word, "\0")))) {
                $errors[] = "{$key}: the {$label} must be argv of at most 256 words.";
            }
        }

        if ($service->kind === ServiceKind::Database && ($service->entrypoint !== null || $service->startCommand !== null || $service->releaseCommand !== null || $service->volumes !== [] || $service->capabilities !== [] || $service->scaling?->replicas !== null)) {
            $errors[] = "{$key}: the engine driver manages a database’s command, volume and replica.";
        }

        if ($service->privatePorts !== []) {
            if (! $web || count($service->privatePorts) > DeploySettings::MAX_PRIVATE_PORTS || count(array_unique($service->privatePorts)) !== count($service->privatePorts)) {
                $errors[] = "{$key}: only app and image services have private ports, at most ".DeploySettings::MAX_PRIVATE_PORTS.', each once.';
            }

            foreach ($service->privatePorts as $port) {
                if ($port < 1 || $port > 65535 || $port === $service->port) {
                    $errors[] = "{$key}: private port {$port} must be 1–65535 and not the service’s port.";
                }
            }
        }

        if ($service->healthcheck instanceof HealthcheckSettings && $service->healthcheck->port !== null && ($service->healthcheck->port < 1 || $service->healthcheck->port > 65535)) {
            $errors[] = "{$key}: the health check port must be 1–65535.";
        }

        $errors = [...$errors, ...array_map(static fn (string $problem): string => "{$key}: {$problem}", FirewallExceptionRules::errors($service->firewallExceptions, $web))];

        if (array_diff($service->capabilities, WorkloadCapability::values()) !== []) {
            $errors[] = "{$key}: capabilities must be among ".implode(', ', WorkloadCapability::values()).'.';
        }

        if ($service->volumes !== [] && ! $web) {
            $errors[] = "{$key}: only app and image services have volumes.";
        }

        foreach ($service->volumes as $index => $path) {
            if (! VolumeMountRules::isMountable($path)) {
                $errors[] = "{$key}: {$path} can’t be a mount path.";
            }

            foreach ($service->volumes as $other => $otherPath) {
                if ($other !== $index && ($path === $otherPath || str_starts_with($path, rtrim($otherPath, '/').'/'))) {
                    $errors[] = "{$key}: the volume at {$path} overlaps {$otherPath}.";
                }
            }
        }

        if ($service->files !== []) {
            if (! $web && $service->kind !== ServiceKind::Worker) {
                $errors[] = "{$key}: managed databases have no config files.";
            }

            foreach (ConfigFileRules::errors($service->files, $service->volumes) as $problem) {
                $errors[] = "{$key}: {$problem}";
            }
        }

        if ($service->provides !== []) {
            $provided = [];

            foreach ($service->provides as $variable) {
                $provided[$variable->key] = $variable->value;
            }

            if (! $web || count($provided) !== count($service->provides)) {
                $errors[] = "{$key}: only app and image services provide variables to connections, each key once.";
            }

            foreach (ProvidedVariables::errors($provided) as $problem) {
                $errors[] = "{$key}: {$problem}";
            }
        }

        if ($service->healthcheck instanceof HealthcheckSettings && ! $web) {
            $errors[] = "{$key}: only app and image services have a health check.";
        }

        if ($service->scaling instanceof BlueprintScaling) {
            foreach (['replicas' => 'replicas', 'cpus' => 'CPUs', 'memoryMb' => 'memory (MB)'] as $field => $label) {
                $value = $service->scaling->{$field};
                [$min, $max] = NumberRangeData::bounds(ScalingSettings::class, $field);

                if ($value !== null && ($value < $min || $value > $max)) {
                    $errors[] = "{$key}: {$label} must be between {$min} and {$max}.";
                }
            }
        }

        $seen = [];

        foreach ($service->variables as $variable) {
            $errors = [...$errors, ...self::variable($variable, $key)];

            if (isset($seen[$variable->key][(int) $variable->previews])) {
                $errors[] = "{$key}: the variable {$variable->key} is defined twice.";
            }

            $seen[$variable->key][(int) $variable->previews] = true;

            foreach (VariableReferences::parse($variable->value) as $reference) {
                if ($reference->scope === 'shared' ? ! isset($shared[$reference->key]) : ($reference->scope !== null && ! isset($byKey[$reference->scope]))) {
                    $errors[] = "{$key}: {$variable->key} references {$reference->name()}, which the blueprint doesn’t define.";
                }
            }
        }

        // jwt() is signed with a secret variable of the same service (D65).
        foreach ($service->variables as $variable) {
            $signingKey = GeneratedValues::signingKey(GeneratedValues::sole($variable->value));

            if ($signingKey === null && preg_match('/\$\{\{\s*jwt\(/', $variable->value) === 1) {
                $errors[] = "{$key}: {$variable->key} must be exactly one jwt() expression.";
            }

            if ($signingKey !== null && ! array_any($service->variables, static fn (BlueprintVariable $other): bool => $other->key === $signingKey && $other->secret && $other !== $variable)) {
                $errors[] = "{$key}: {$variable->key} is signed with {$signingKey}, which must be a secret variable of the same service.";
            }
        }

        $targets = [];

        foreach ($service->connections as $connection) {
            $target = $byKey[$connection->to] ?? null;

            if ($target === null || $target === $service) {
                $errors[] = "{$key}: it connects to {$connection->to}, which isn’t another service of the blueprint.";

                continue;
            }

            if ($target->kind !== ServiceKind::Database && $target->kind !== ServiceKind::External && ! $target->kind->isWeb()) {
                $errors[] = "{$key}: {$connection->to} has no address to connect to.";
            }

            if (isset($targets[$connection->to])) {
                $errors[] = "{$key}: it connects to {$connection->to} twice.";
            }

            $targets[$connection->to] = true;
        }

        return $errors;
    }

    /**
     * What is wrong with a cron schedule, without the service's key
     * (templates name the Compose service instead).
     *
     * @return list<string>
     */
    public static function scheduleProblems(ScheduleSettings $schedule): array
    {
        $errors = [];

        if (($problem = CronGrammar::error($schedule->cron)) !== null) {
            $errors[] = $problem;
        }

        if (($problem = CronGrammar::timeZoneError($schedule->timeZone)) !== null) {
            $errors[] = $problem;
        }

        if ($schedule->timeoutSeconds !== null && ($schedule->timeoutSeconds < ScheduleSettings::MIN_TIMEOUT_SECONDS || $schedule->timeoutSeconds > ScheduleSettings::MAX_TIMEOUT_SECONDS)) {
            $errors[] = 'a run timeout is between '.ScheduleSettings::MIN_TIMEOUT_SECONDS.' seconds and 24 hours.';
        }

        foreach ($schedule->request instanceof CronRequest ? CronRequestRules::errors($schedule->request) : [] as $field => $problem) {
            $errors[] = "request {$field}: {$problem}";
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private static function schedule(ScheduleSettings $schedule, string $key): array
    {
        return array_map(static fn (string $problem): string => "{$key}: {$problem}", self::scheduleProblems($schedule));
    }

    /**
     * @return list<string>
     */
    private static function build(BlueprintBuild $build, string $key): array
    {
        $errors = [];

        if ($build->repository !== null && ! PublicId::isValid($build->repository, 'ghr') && ! PublicId::isValid($build->repository, 'gir')) {
            $errors[] = "{$key}: the repository must be one of the team’s repositories.";
        }

        if ($build->branch !== null && ! GitRef::isValid('refs/heads/'.$build->branch)) {
            $errors[] = "{$key}: “{$build->branch}” isn’t a valid branch name.";
        }

        if ($build->builder !== null && ! in_array($build->builder, BlueprintBuild::BUILDERS, true)) {
            $errors[] = "{$key}: the builder must be one of ".implode(', ', BlueprintBuild::BUILDERS).'.';
        }

        if ($build->target !== null && preg_match(Grammar::STAGE_NAME, $build->target) !== 1) {
            $errors[] = "{$key}: “{$build->target}” isn’t a valid build stage.";
        }

        foreach (['install command' => $build->installCommand, 'build command' => $build->buildCommand] as $label => $command) {
            if ($command !== null && (strlen($command) > 4096 || str_contains($command, "\0"))) {
                $errors[] = "{$key}: the {$label} is too long.";
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private static function variable(BlueprintVariable $variable, string $owner): array
    {
        $errors = [];

        if (! VariableKey::isValid($variable->key)) {
            $errors[] = "{$owner}: “{$variable->key}” isn’t a valid variable name.";
        }

        if (strlen($variable->value) > VariableKey::MAX_VALUE_BYTES || str_contains($variable->value, "\0")) {
            $errors[] = "{$owner}: {$variable->key} is too long.";
        }

        if (VariableReferences::invalid($variable->value) !== []) {
            $errors[] = "{$owner}: {$variable->key} has an invalid \${{ }} expression.";
        }

        return $errors;
    }
}
