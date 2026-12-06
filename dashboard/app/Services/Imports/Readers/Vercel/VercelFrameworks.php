<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Vercel;

/**
 * What a Vercel framework preset (`project.framework`) becomes on
 * launchroom: a server it starts itself, or static files. Presets not
 * listed are decided by the production deployment: functions mean a
 * server, none mean static files.
 */
final class VercelFrameworks
{
    /** Presets that build a server launchroom runs (`next start`, a Node or Python server). */
    public const array SERVER = [
        'nextjs', 'remix', 'react-router', 'nuxtjs', 'sveltekit', 'sveltekit-1', 'solidstart', 'solidstart-1',
        'tanstack-start', 'hydrogen', 'redwoodjs', 'blitzjs', 'nitro', 'h3', 'hono', 'express', 'nestjs',
        'fastify', 'koa', 'elysia', 'xmcp', 'fastapi', 'flask', 'django',
    ];

    /** Presets that build static files. */
    public const array STATIC = [
        'vite', 'create-react-app', 'vue', 'angular', 'gatsby', 'hugo', 'jekyll', 'eleventy', 'docusaurus',
        'docusaurus-2', 'vuepress', 'vitepress', 'hexo', 'gridsome', 'ember', 'svelte', 'preact', 'umijs',
        'stencil', 'ionic-react', 'ionic-angular', 'polymer', 'scully', 'brunch', 'middleman', 'zola', 'saber',
        'sanity', 'sanity-v3', 'storybook', 'parcel', 'dojo', 'docsify', 'mkdocs',
    ];

    /** Presets that build either, by adapter (Astro static or with @astrojs/vercel). */
    public const array EITHER = ['astro', 'qwik', 'analog'];

    /** Presets whose Vercel build uses a Vercel adapter that needs swapping for a Node one. */
    public const array ADAPTERS = [
        'sveltekit' => 'SvelteKit builds for Vercel with adapter-vercel or adapter-auto. Switch to @sveltejs/adapter-node so it runs as a server here.',
        'sveltekit-1' => 'SvelteKit builds for Vercel with adapter-vercel or adapter-auto. Switch to @sveltejs/adapter-node so it runs as a server here.',
        'astro' => 'Astro builds for Vercel with @astrojs/vercel. Switch to @astrojs/node (standalone) so it runs as a server here.',
        'solidstart' => 'SolidStart builds for Vercel with its Vercel preset. Switch to the node-server preset so it runs as a server here.',
        'solidstart-1' => 'SolidStart builds for Vercel with its Vercel preset. Switch to the node-server preset so it runs as a server here.',
    ];

    /** The kind a preset builds, or null when the deployment decides. */
    public static function server(?string $framework): ?bool
    {
        return match (true) {
            $framework === null => null,
            in_array($framework, self::SERVER, true) => true,
            in_array($framework, self::STATIC, true) => false,
            default => null,
        };
    }
}
