<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use App\Data\Imports\SourceUnsupported;
use App\Enums\Imports\UnsupportedFeature;
use App\Support\Ingress\RouteRules;
use App\Support\Protocol\Limits;

/**
 * Translates a hosted site's redirect, rewrite and header rules into what
 * launchroom has (docs/25 §2.3, D126, D127): a rule that sends a whole
 * domain elsewhere becomes that domain's redirect, headers on every path
 * become the domains' response headers. launchroom's path rules only pass
 * a path on to another service, so redirects, rewrites and headers for
 * single paths are listed as notes. The single-page fallback
 * (`/* → /index.html 200`) needs nothing: static sites fall back to
 * index.html already. Pure.
 */
final class HostedRouting
{
    /** How many examples a note names before "and N more". */
    private const int EXAMPLES = 3;

    /**
     * @param  list<PathRule>  $rules  redirects and rewrites, in the order the platform applies them
     * @param  list<HeaderRule>  $headers
     * @param  list<string>  $hostnames  the site's own domains (lowercase)
     */
    public static function translate(array $rules, array $headers, array $hostnames, string $platform): HostedRoutes
    {
        $redirects = [];
        $paths = [];
        $proxies = [];
        $unsupported = [];

        foreach ($rules as $rule) {
            $from = $rule->fromHost();
            $to = $rule->toHost();

            if ($from !== null && ! $rule->isRewrite() && $rule->fromEveryPath() && $to !== null && $to !== $from && ! $rule->conditional) {
                $redirects[$from] ??= $to;

                continue;
            }

            if ($rule->isRewrite() && $rule->fromEveryPath() && in_array($rule->to, ['/index.html', '/'], true) && ! $rule->conditional) {
                continue;
            }

            if ($rule->isRewrite() && $to !== null && ! in_array($to, $hostnames, true)) {
                $proxies[] = $rule->describe();
            } else {
                $paths[] = $rule->describe();
            }
        }

        if ($proxies !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::PathRouting, self::list(
                "{$platform} passes these paths on to other addresses: ",
                $proxies,
                '. launchroom routes paths only to services of the same project; move them into the app, or add a path rule after the import if the target runs on launchroom too.',
            ));
        }

        if ($paths !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::PathRouting, self::list(
                'These redirect and rewrite rules aren’t imported: ',
                $paths,
                '. launchroom has no redirects or rewrites for single paths; handle them in the app.',
            ));
        }

        $set = [];
        $skipped = [];
        $rejected = [];

        foreach ($headers as $rule) {
            if (array_any(array_keys($rule->headers), static fn (string $name): bool => strcasecmp($name, NetlifyHeaders::BASIC_AUTH) === 0)) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::BasicAuth, "{$rule->path} asks for a password at {$platform} (Basic-Auth). Protect the service in launchroom instead.");
            }

            $headersOf = array_filter($rule->headers, static fn (string $value, string $name): bool => strcasecmp($name, NetlifyHeaders::BASIC_AUTH) !== 0, ARRAY_FILTER_USE_BOTH);

            if ($headersOf === []) {
                continue;
            }

            if (! $rule->everyPath() || $rule->conditional) {
                $skipped[] = $rule->path;

                continue;
            }

            foreach ($headersOf as $name => $value) {
                $valid = RouteRules::headerName($name);
                $clean = RouteRules::headerValue($value);

                if ($valid === null || $clean === null || (count($set) >= Limits::ROUTE_HEADERS && ! isset($set[$valid]))) {
                    $rejected[] = $name;

                    continue;
                }

                $set[$valid] = $clean;
            }
        }

        if ($skipped !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, self::list(
                'Headers for ',
                array_values(array_unique($skipped)),
                ' aren’t imported: launchroom sets response headers for the whole domain.',
            ));
        }

        if ($rejected !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, self::list(
                'These headers can’t be set on a launchroom domain: ',
                array_values(array_unique($rejected)),
                '.',
            ));
        }

        return new HostedRoutes($redirects, $set, $unsupported);
    }

    /**
     * @param  list<string>  $items
     */
    private static function list(string $before, array $items, string $after): string
    {
        $shown = implode(', ', array_slice($items, 0, self::EXAMPLES));
        $more = count($items) - self::EXAMPLES;

        return $before.$shown.($more > 0 ? " and {$more} more" : '').$after;
    }
}
