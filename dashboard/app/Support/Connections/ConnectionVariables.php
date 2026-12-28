<?php

declare(strict_types=1);

namespace App\Support\Connections;

use App\Data\Services\BucketSource;
use App\Data\Services\DatabaseSource;
use App\Data\Services\ExternalSource;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Drivers\StorageEngines\StorageEngines;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\VariableExposure;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Connection;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Support\External\ExternalPresetVariables;

/**
 * What a connection from → to injects (docs/06 §3.2): framework-aware names
 * for databases, what the provider declares itself (ProvidedVariables, D65),
 * or `<SLUG>_URL` for app → app. Values are reference templates
 * (environment-relative), never resolved secrets. Shared by the canvas
 * preview and CreateConnection, so both apply the same rules.
 */
final readonly class ConnectionVariables
{
    public function __construct(
        private DatabaseEngines $engines,
        private StorageEngines $storage,
        private ExternalPresetVariables $external,
    ) {}

    /**
     * @return array<string, string> key => reference template
     *
     * @throws DomainRuleViolation when the connection isn't possible
     */
    public function for(Service $from, Service $to, ConnectionMode $mode, ConnectionStyle $style): array
    {
        if ($from->id === $to->id) {
            throw DomainRuleViolation::on('to', 'A service can’t connect to itself.');
        }

        if ($from->project_id !== $to->project_id) {
            throw DomainRuleViolation::on('to', 'Connect two services of the same project.');
        }

        $source = $to->source;

        if ($from->source instanceof ExternalSource) {
            throw DomainRuleViolation::on('from', 'An external service runs elsewhere: connect your apps to it instead.');
        }

        if ($source instanceof ExternalSource) {
            if ($mode === ConnectionMode::Public) {
                throw DomainRuleViolation::on('mode', 'An external service is reached at its own address.');
            }

            if (Connection::query()->where('from_service_id', $from->id)->where('to_service_id', $to->id)->exists()) {
                throw DomainRuleViolation::conflict("{$from->name} is already connected to {$to->name}.");
            }

            $variables = $this->withoutBrowserSecrets($to, $this->external->connectionVariables($source, $style, $to->slug));

            if ($variables === []) {
                throw DomainRuleViolation::on('style', "{$source->label()} doesn’t offer these names.");
            }

            return $variables;
        }

        if (! $source instanceof DatabaseSource && ! $to->kind->isWeb()) {
            throw DomainRuleViolation::on('to', 'Workers and crons have no address to connect to.');
        }

        if ($source instanceof DatabaseSource && $mode === ConnectionMode::Public) {
            throw DomainRuleViolation::on('mode', 'Databases are private (docs: public database access is an admin-only toggle).');
        }

        if ($source instanceof BucketSource && $mode === ConnectionMode::Public) {
            throw DomainRuleViolation::on('mode', 'Apps reach a Bucket service on the private network. Add a domain to it for public files.');
        }

        if (Connection::query()->where('from_service_id', $from->id)->where('to_service_id', $to->id)->exists()) {
            throw DomainRuleViolation::conflict("{$from->name} is already connected to {$to->name}.");
        }

        if ($source instanceof DatabaseSource) {
            $variables = $this->engines->for($source->engine)->connectionVariables($style, $to->slug);

            if ($variables === []) {
                throw DomainRuleViolation::on('style', 'A Next.js cache connects to Valkey or Redis.');
            }

            return $variables;
        }

        if ($source instanceof BucketSource) {
            return $this->storage->for($source->engine)->connectionVariables($to->slug);
        }

        // Provided variables say themselves which address they use.
        $provided = ProvidedVariables::of($to);

        if ($provided !== null) {
            return $provided;
        }

        $key = strtoupper(str_replace('-', '_', $to->slug)).'_URL';
        $exported = $mode === ConnectionMode::Public ? 'PUBLIC_URL' : 'PRIVATE_URL';

        return [$key => "\${{{$to->slug}.{$exported}}}"];
    }

    /**
     * Leaves out the names a browser reads whose row is a secret here, such
     * as NEXT_PUBLIC_SENTRY_DSN of a DSN stored as one.
     *
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    private function withoutBrowserSecrets(Service $to, array $variables): array
    {
        $browser = array_filter($variables, VariableExposure::isBrowserInlined(...), ARRAY_FILTER_USE_KEY);

        if ($browser === []) {
            return $variables;
        }

        $secrets = Variable::query()->where('project_id', $to->project_id)->where('service_id', $to->id)->whereNull('connection_id')
            ->where('type', VariableType::Secret->value)->pluck('key')
            ->map(static fn (mixed $key): string => '${{'.$to->slug.'.'.(is_string($key) ? $key : '').'}}')->all();

        return array_diff_key($variables, array_intersect($browser, $secrets));
    }

    /**
     * Databases and Bucket services are private, and provided variables say
     * themselves which address they use.
     *
     * @return list<ConnectionMode>
     */
    public static function modes(Service $to): array
    {
        return $to->source instanceof DatabaseSource || $to->source instanceof BucketSource || $to->source instanceof ExternalSource || ProvidedVariables::of($to) !== null
            ? [ConnectionMode::Private]
            : [ConnectionMode::Private, ConnectionMode::Public];
    }

    /**
     * @return list<ConnectionStyle>
     */
    public static function styles(Service $to): array
    {
        $source = $to->source;

        if ($source instanceof ExternalSource) {
            return ExternalPresetVariables::styles($source);
        }

        if (! $source instanceof DatabaseSource) {
            return [ConnectionStyle::Url];
        }

        // The Next.js cache style (D155) only for Valkey and Redis.
        return in_array($source->engine, [DatabaseEngine::Valkey, DatabaseEngine::Redis], true)
            ? ConnectionStyle::cases()
            : [ConnectionStyle::Url, ConnectionStyle::Laravel, ConnectionStyle::Parts];
    }

    /**
     * Laravel apps (and their workers and crons) get Laravel names, the rest
     * one URL variable. The framework comes from the app's last build plan;
     * before its first plan the icon picked when it was added is the only
     * hint there is.
     */
    public static function defaultStyle(Service $from, Service $to): ConnectionStyle
    {
        $styles = self::styles($to);
        $app = $from->parent ?? $from;
        $framework = $app->instances()->get(['id', 'plan'])
            ->map(static fn (ServiceInstance $instance): ?string => $instance->plan?->summary?->framework)
            ->first(static fn (?string $framework): bool => $framework !== null);

        // An external service picks by framework too (D159): Laravel names, SMTP for Django.
        if ($to->source instanceof ExternalSource) {
            return ExternalPresetVariables::defaultStyle($to->source, $framework ?? match ($app->icon) {
                'laravel', 'django' => $app->icon,
                // A Django app that runs from an image, so no build plan names its framework.
                'glitchtip' => 'django',
                default => null,
            });
        }

        // A Next.js app connecting to a cache gets the shared cache (D155).
        if ($to->source instanceof DatabaseSource && $to->source->isCache() && $from->parent_service_id === null
            && ($framework !== null ? $framework === 'next' : $from->icon === 'nextjs')) {
            return ConnectionStyle::NextCache;
        }

        $laravel = $framework !== null ? $framework === 'laravel' : $app->icon === 'laravel' || $from->icon === 'laravel';

        return $laravel && in_array(ConnectionStyle::Laravel, $styles, true) ? ConnectionStyle::Laravel : ConnectionStyle::Url;
    }
}
