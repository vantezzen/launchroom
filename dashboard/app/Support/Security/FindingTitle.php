<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Enums\Security\Severity;

/**
 * A finding's title in plain words (docs/22 §9.3, D125): the product, what
 * an attacker could do to the service and the severity, "OpenSSL bug can
 * crash clickhouse (medium)", instead of the advisory's first sentence.
 * The kind comes from the advisories' CWE ids (the most serious one,
 * {@see FixGroup::kinds()}); without a mapped CWE it says "OpenSSL
 * vulnerability in clickhouse". Pure.
 */
final class FindingTitle
{
    /** What it does to the service, by FixGroup impact kind; `%s` is the service. */
    private const array PHRASES = [
        'run code on the server' => 'lets attackers run code in %s',
        'read or change the database' => 'can expose %s’s database',
        'get past authorization' => 'lets attackers skip %s’s access checks',
        'make the server send requests for them' => 'can make %s send requests for attackers',
        'read files on the server' => 'can expose files in %s',
        'smuggle requests past checks' => 'can smuggle requests past %s’s checks',
        'change the app’s objects' => 'can change %s’s internal objects',
        'read data they shouldn’t see' => 'can leak data from %s',
        'serve poisoned pages from the cache' => 'can poison %s’s cache',
        'inject scripts into pages' => 'can inject scripts into %s’s pages',
        'send visitors to other sites' => 'can send %s’s visitors to other sites',
        'crash or slow down the service' => 'can crash %s',
    ];

    /** Package names (lowercase, exact) people know by another name. */
    private const array PRODUCTS = [
        'openssl' => 'OpenSSL', 'nodejs' => 'Node.js', 'node' => 'Node.js', 'next' => 'Next.js',
        'python' => 'Python', 'python3' => 'Python', 'php' => 'PHP', 'ruby' => 'Ruby', 'stdlib' => 'Go',
        'glibc' => 'glibc', 'libc6' => 'glibc', 'libc-bin' => 'glibc', 'musl' => 'musl', 'zlib1g' => 'zlib',
        'react' => 'React', 'react-dom' => 'React', 'django' => 'Django', 'flask' => 'Flask',
        'laravel/framework' => 'Laravel', 'rails' => 'Rails', 'railties' => 'Rails', 'actionpack' => 'Rails',
        'express' => 'Express', 'vite' => 'Vite', 'frankenphp' => 'FrankenPHP', 'caddy' => 'Caddy',
        'apache2' => 'Apache', 'httpd' => 'Apache', 'postgresql' => 'PostgreSQL', 'redis' => 'Redis',
    ];

    /** Name prefixes of one product (`libssl3`, `php8.3-fpm`, `libpython3.12`). */
    private const array PREFIXES = [
        'libssl' => 'OpenSSL', 'libcrypto' => 'OpenSSL', 'libcurl' => 'curl', 'curl' => 'curl',
        'libpython' => 'Python', 'python3.' => 'Python', 'php8' => 'PHP', 'php-' => 'PHP',
        'libruby' => 'Ruby', 'ruby3' => 'Ruby', 'openjdk' => 'Java', 'aspnetcore' => '.NET', 'dotnet' => '.NET',
        'postgresql-' => 'PostgreSQL', 'libpq' => 'PostgreSQL',
    ];

    /**
     * @param  list<string>  $cweIds  of the finding's advisories
     */
    public static function for(string $package, array $cweIds, string $service, Severity $severity): string
    {
        $kind = FixGroup::kinds($cweIds)[0] ?? null;
        $product = self::product($package);
        $title = $kind !== null && isset(self::PHRASES[$kind])
            ? $product.' bug '.sprintf(self::PHRASES[$kind], $service)
            : "{$product} vulnerability in {$service}";

        return $severity === Severity::Unknown ? $title : $title.' ('.strtolower($severity->label()).')';
    }

    /** "OpenSSL" for `libssl3`, `lodash` for `lodash`, `frankenphp` for a Go module path. */
    public static function product(string $package): string
    {
        $name = strtolower($package);

        if (isset(self::PRODUCTS[$name])) {
            return self::PRODUCTS[$name];
        }

        foreach (self::PREFIXES as $prefix => $product) {
            if (str_starts_with($name, $prefix)) {
                return $product;
            }
        }

        // Go module paths ("github.com/dunglas/frankenphp"): the last part.
        if (preg_match('~^[a-z0-9.-]+\.[a-z]{2,}/~', $name) === 1) {
            $last = basename($name);

            return self::PRODUCTS[$last] ?? $last;
        }

        return $package;
    }
}
