<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * One redirect or rewrite rule of a hosted platform's config file
 * (`vercel.json` `redirects`/`rewrites`, Netlify `[[redirects]]` and
 * `_redirects`), as written: `from` is a path pattern or an absolute URL,
 * `to` a path or URL. A status of 200 is a rewrite (Netlify's proxy rule).
 */
final readonly class PathRule
{
    public function __construct(
        public string $from,
        public string $to,
        public int $status = 301,
        /** Netlify `!`/`force = true`: applies even when a file exists at the path. */
        public bool $force = false,
        /** The rule only applies under conditions (headers, cookies, countries, query, roles). */
        public bool $conditional = false,
    ) {}

    public function isRewrite(): bool
    {
        return $this->status === 200;
    }

    /** The host of an absolute `from` (`https://old.example.com/*`), lowercased; null for a path. */
    public function fromHost(): ?string
    {
        return $this->host($this->from);
    }

    /** The host of an absolute `to`, lowercased; null for a path. */
    public function toHost(): ?string
    {
        return $this->host($this->to);
    }

    /** `from` matches every path of its host or site (`/*`, `/:path*`, `/(.*)`). */
    public function fromEveryPath(): bool
    {
        $path = $this->fromHost() === null ? $this->from : (string) parse_url($this->from, PHP_URL_PATH);

        return in_array($path, ['/*', '/**', '/:path*', '/:path(.*)', '/(.*)', '/:splat*'], true);
    }

    /** `to` keeps the matched path (`:splat`, `:path*`, `$1`). */
    public function keepsPath(): bool
    {
        return preg_match('/:splat|:path\*?|\$1/', $this->to) === 1;
    }

    public function describe(): string
    {
        return "{$this->from} → {$this->to} ({$this->status})";
    }

    private function host(string $value): ?string
    {
        if (preg_match('#^https?://#i', $value) !== 1) {
            return null;
        }

        $host = parse_url($value, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
