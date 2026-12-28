<?php

declare(strict_types=1);

namespace App\Support\Canvas;

use App\Data\Canvas\DetectedPlanData;
use App\Data\Services\BucketSource;
use App\Data\Services\DatabaseSource;
use App\Data\Services\ExternalSource;
use App\Data\Services\GitSource;
use App\Data\Services\ImageSource;
use App\Enums\DatabaseEngine;
use App\Enums\Git\GitProviderKind;
use App\Enums\ServiceKind;
use App\Models\Deployment;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Support\External\ExternalCatalog;
use App\Support\External\ExternalPresetDefinition;
use App\Support\Images\ImageReference;

/**
 * The glyph key and one-line description of a service on the canvas.
 * Glyph keys are a closed vocabulary the UI maps to monochrome icons.
 */
final class ServiceGlyph
{
    /** Glyphs the UI knows; anything else falls back by kind. */
    public const array KNOWN = [
        'postgres', 'mysql', 'redis', 'valkey', 'mongodb', 'nginx', 'docker', 'github', 'gitlab', 'git',
        'nextjs', 'laravel', 'node', 'python', 'django', 'fastapi', 'flask', 'vite', 'static',
        'nuxt', 'remix', 'astro', 'svelte', 'bun', 'deno', 'go', 'rust',
        'worker', 'cron', 'app',
        // One-click apps and stacks (templates and Compose imports, docs/17 §3.2).
        'umami', 'plausible', 'uptimekuma', 'n8n', 'ghost', 'gitea', 'forgejo', 'meilisearch', 'pocketbase',
        'metabase', 's3', 'clickhouse', 'mariadb', 'rails', 'ruby', 'php', 'celery', 'sidekiq', 'minio',
        'wordpress', 'grafana', 'nextcloud', 'mongodb', 'supabase', 'listmonk',
        'appwrite', 'appsmith', 'elasticsearch', 'kibana', 'keycloak', 'odoo', 'prometheus',
        'rabbitmq', 'langfuse', 'anubis', 'glitchtip',
        // External services (D159).
        'postmark', 'resend', 'ses', 'email', 'cloud',
        // Parts of a stack without a mark of their own (Supabase, D65).
        'auth', 'api', 'realtime', 'storage',
    ];

    /** Image repository names (last path segment) with their own glyph. */
    private const array IMAGE_GLYPHS = [
        'postgres' => 'postgres',
        'mysql' => 'mysql',
        'mariadb' => 'mariadb',
        'redis' => 'redis',
        'valkey' => 'valkey',
        'mongo' => 'mongodb',
        'nginx' => 'nginx',
        'node' => 'node',
        'python' => 'python',
        'umami' => 'umami',
        'community-edition' => 'plausible',
        'uptime-kuma' => 'uptimekuma',
        'n8n' => 'n8n',
        'ghost' => 'ghost',
        'gitea' => 'gitea',
        'forgejo' => 'forgejo',
        'meilisearch' => 'meilisearch',
        'pocketbase' => 'pocketbase',
        'metabase' => 'metabase',
        'versitygw' => 's3',
        'clickhouse-server' => 'clickhouse',
        'minio' => 'minio',
        'wordpress' => 'wordpress',
        'grafana' => 'grafana',
        'nextcloud' => 'nextcloud',
        'appwrite' => 'appwrite',
        'appsmith-ce' => 'appsmith',
        'elasticsearch' => 'elasticsearch',
        'kibana' => 'kibana',
        'keycloak' => 'keycloak',
        'odoo' => 'odoo',
        'prometheus' => 'prometheus',
        'rabbitmq' => 'rabbitmq',
        'langfuse' => 'langfuse',
        'langfuse-worker' => 'langfuse',
        'anubis' => 'anubis',
        'glitchtip' => 'glitchtip',
        'postgresql' => 'postgres',
        'php' => 'php',
        'ruby' => 'ruby',
    ];

    /**
     * A service's logo where it runs: the framework its build detected
     * (D108), else the source's mark.
     */
    public static function forInstance(ServiceInstance $instance, ?Deployment $latest = null): string
    {
        $logo = self::logo($instance->service, self::framework($instance, $latest));

        // No framework mark: the language its build detected beats the git host's.
        if ($instance->service->kind === ServiceKind::App && $instance->service->icon === null && in_array($logo, ['github', 'gitlab', 'gitea', 'git'], true)) {
            return self::frameworkGlyph(self::provider($instance, $latest)) ?? $logo;
        }

        return $logo;
    }

    /**
     * The detected framework ("Next.js"): from the live deployment's build,
     * else the latest one's, else the instance's plan preview.
     */
    public static function framework(ServiceInstance $instance, ?Deployment $latest = null): ?string
    {
        $framework = $instance->activeDeployment?->plan?->framework() ?? $latest?->plan?->framework() ?? $instance->plan?->summary?->framework;

        return $framework !== null && $framework !== '' ? DetectedPlanData::frameworkLabel($framework) : null;
    }

    /**
     * The build's language ("node", "go"), the same way as framework().
     */
    private static function provider(ServiceInstance $instance, ?Deployment $latest): ?string
    {
        return $instance->activeDeployment?->plan?->summary->provider ?? $latest?->plan?->summary->provider ?? $instance->plan?->summary?->provider;
    }

    public static function logo(Service $service, ?string $framework = null): string
    {
        if ($service->icon !== null && in_array($service->icon, self::KNOWN, true)) {
            return $service->icon;
        }

        $source = $service->source;

        return match ($service->kind) {
            ServiceKind::Database => $source instanceof DatabaseSource ? $source->engine->value : 'postgres',
            ServiceKind::Bucket => 's3',
            ServiceKind::External => $source instanceof ExternalSource ? (ExternalCatalog::find($source->preset)?->logo() ?? 'cloud') : 'cloud',
            ServiceKind::Worker => 'worker',
            ServiceKind::Cron => 'cron',
            ServiceKind::Image => $source instanceof ImageSource ? self::imageGlyph($source->reference) : 'docker',
            ServiceKind::App => self::frameworkGlyph($framework) ?? ($source instanceof GitSource ? self::providerGlyph($source) : 'github'),
        };
    }

    /**
     * @param  string|null  $databaseVersion  an instance's own major version after an upgrade (D148)
     */
    public static function subtitle(Service $service, ?string $framework = null, ?string $databaseVersion = null): string
    {
        $source = $service->source;

        if ($source instanceof DatabaseSource && $databaseVersion !== null) {
            $source = new DatabaseSource($source->engine, $databaseVersion, $source->flavour);
        }

        return match (true) {
            $service->kind->requiresParent() => ($service->kind === ServiceKind::Cron ? 'Cron of ' : 'Worker of ').($service->parent->name ?? 'an app'),
            $source instanceof DatabaseSource => $source->isCache() ? 'Next.js cache, '.$source->engine->label().' '.$source->version : $source->engine->label().' '.$source->version,
            $source instanceof ImageSource => self::imageName($source->reference),
            $source instanceof BucketSource => count($source->buckets) === 1 ? 'Bucket '.$source->buckets[0]->name : count($source->buckets).' buckets',
            $source instanceof GitSource => $framework ?? $source->fullName,
            $source instanceof ExternalSource => self::externalName(ExternalCatalog::find($source->preset)),
            default => $service->kind->label(),
        };
    }

    /** What an external service is, under its name ("Email", "Payments", "Neon database"). */
    private static function externalName(?ExternalPresetDefinition $preset): string
    {
        return match (true) {
            ! $preset instanceof ExternalPresetDefinition, $preset->isValues() => 'Keys and values',
            $preset->id === 'smtp' => 'Email over SMTP',
            $preset->sendsEmail() => 'Email',
            $preset->engine() instanceof DatabaseEngine => $preset->label().' database',
            default => $preset->categoryNoun(),
        };
    }

    public static function shortImage(string $reference): string
    {
        $parsed = ImageReference::tryParse($reference);

        if (! $parsed instanceof ImageReference) {
            return $reference;
        }

        $name = $parsed->repository;

        if (str_starts_with($name, 'library/')) {
            $name = substr($name, strlen('library/'));
        }

        return $name.($parsed->tag !== null ? ':'.$parsed->tag : ($parsed->digest !== null ? '@'.substr($parsed->digest, 7, 12) : ''));
    }

    /**
     * An image as people name it: `nginx:1.27`, or `acme/shop-web` for one
     * pinned by digest (the digest belongs to the deployment, not the node).
     */
    public static function imageName(string $reference): string
    {
        $parsed = ImageReference::tryParse($reference);

        if (! $parsed instanceof ImageReference) {
            return $reference;
        }

        $name = str_starts_with($parsed->repository, 'library/') ? substr($parsed->repository, strlen('library/')) : $parsed->repository;

        return $name.($parsed->tag !== null ? ':'.$parsed->tag : '');
    }

    /**
     * The glyph of an image reference (`ghcr.io/umami-software/umami:3` → `umami`).
     */
    public static function forImage(string $reference): string
    {
        return self::imageGlyph($reference);
    }

    private static function imageGlyph(string $reference): string
    {
        $parsed = ImageReference::tryParse($reference);
        $repository = $parsed instanceof ImageReference ? $parsed->repository : $reference;
        $last = basename($repository);

        return self::IMAGE_GLYPHS[$last] ?? 'docker';
    }

    /**
     * The git provider's mark for an app without a detected framework (docs/19).
     */
    private static function providerGlyph(GitSource $source): string
    {
        return match ($source->provider) {
            GitProviderKind::GitLab => 'gitlab',
            GitProviderKind::Gitea => 'gitea',
            GitProviderKind::Git => 'git',
            default => 'github',
        };
    }

    /**
     * The glyph of a detected framework or language: its label ("Next.js",
     * DetectedPlanData::frameworkLabel) or key ("next", a provider).
     */
    private static function frameworkGlyph(?string $framework): ?string
    {
        if ($framework === null) {
            return null;
        }

        $key = strtolower($framework);

        return match (true) {
            str_contains($key, 'next') => 'nextjs',
            str_contains($key, 'nuxt') => 'nuxt',
            str_contains($key, 'remix'), str_contains($key, 'react router'), str_contains($key, 'react-router') => 'remix',
            str_contains($key, 'astro') => 'astro',
            str_contains($key, 'svelte') => 'svelte',
            // Laravel Rust and Laravel Go go by their language (D174).
            in_array($key, ['laravel rust', 'laravel-rust'], true) => 'rust',
            in_array($key, ['laravel go', 'laravel-go'], true) => 'go',
            str_contains($key, 'laravel') => 'laravel',
            str_contains($key, 'symfony'), $key === 'php' => 'php',
            str_contains($key, 'django') => 'django',
            str_contains($key, 'fastapi') => 'fastapi',
            str_contains($key, 'flask') => 'flask',
            str_contains($key, 'rails') => 'rails',
            $key === 'ruby' => 'ruby',
            str_contains($key, 'vite') => 'vite',
            str_contains($key, 'static') => 'static',
            str_contains($key, 'python'), $key === 'litestar' => 'python',
            $key === 'bun' => 'bun',
            $key === 'deno' => 'deno',
            $key === 'go', $key === 'golang' => 'go',
            $key === 'rust', $key === 'rocket' => 'rust',
            str_contains($key, 'node'), in_array($key, ['express', 'fastify', 'nestjs', 'hono'], true) => 'node',
            default => null,
        };
    }
}
