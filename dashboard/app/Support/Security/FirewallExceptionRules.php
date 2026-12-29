<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Data\Blueprints\BlueprintFirewallException;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;

/**
 * Web firewall exceptions a template brings (D137, docs/22 §6.4): the
 * exceptions people add by hand, narrowed. A rule must be a detection rule
 * of the pinned CRS (911000–944999 and known by name, so a typo can't slip
 * through), every exception needs a path prefix below `/` (except for
 * {@see WHOLE_SERVICE}, a template never turns a rule off for a whole
 * service), canonical (no `//`, `.` or `..` segments), at most 16 per
 * service. An exception without a rule leaves the POST bodies of one exact
 * address uninspected (D190), for apps that receive code or queries as
 * content, such as an error tracker. Pure.
 */
final class FirewallExceptionRules
{
    public const int MAX_PER_SERVICE = 16;

    /**
     * Rules a template may turn off for the whole service (`path: /`, D188):
     * 930130 refuses addresses that name files like `package.json` or
     * `.gitignore`. A code host shows such files under every repository's
     * own path, and serves none of its own.
     */
    public const array WHOLE_SERVICE = [930130];

    /**
     * @param  list<BlueprintFirewallException>  $exceptions
     * @return list<string>
     */
    public static function errors(array $exceptions, bool $web): array
    {
        if ($exceptions === []) {
            return [];
        }

        $errors = [];

        if (! $web) {
            $errors[] = 'only app and image services have firewall exceptions.';
        }

        if (count($exceptions) > self::MAX_PER_SERVICE) {
            $errors[] = 'a service has at most '.self::MAX_PER_SERVICE.' firewall exceptions.';
        }

        $seen = [];

        foreach ($exceptions as $exception) {
            $error = self::error($exception->rule, $exception->path);

            if ($error !== null) {
                $errors[] = $error;
            }

            $key = ($exception->rule ?? 'body').' '.$exception->path;

            if (isset($seen[$key])) {
                $errors[] = $exception->rule === null
                    ? "the firewall exception for the content of {$exception->path} is listed twice."
                    : "the firewall exception for rule {$exception->rule} under {$exception->path} is listed twice.";
            }

            $seen[$key] = true;
        }

        return $errors;
    }

    /** Why one exception isn't allowed, or null. */
    public static function error(?int $rule, string $path): ?string
    {
        if ($rule === null) {
            return preg_match(Grammar::WAF_BODY_PATH, $path) === 1 ? null
                : "the address “{$path}” must be exact, like /api/*/envelope/: * stands for one part between slashes and can’t be the first.";
        }

        if ($rule < Limits::WAF_EXCLUDABLE_MIN || $rule > Limits::WAF_EXCLUDABLE_MAX || ! CrsRules::isKnown($rule)) {
            return "rule {$rule} isn’t a detection rule of the web firewall (".Limits::WAF_EXCLUDABLE_MIN.'–'.Limits::WAF_EXCLUDABLE_MAX.').';
        }

        if ($path === '/' && in_array($rule, self::WHOLE_SERVICE, true)) {
            return null;
        }

        if ($path === '/' || preg_match(Grammar::WAF_PATH_PREFIX, $path) !== 1 || str_contains($path, '//') || preg_match('#/\.\.?(?:/|$)#', $path) === 1) {
            return "the firewall exception path “{$path}” must be a path prefix below / like /remote.php/ (letters, digits, . _ ~ - and /, up to 128 characters).";
        }

        return null;
    }

    /**
     * What the exceptions turn off, one sentence per path in the order they
     * appear: "Turns off 4 firewall rules under /remote.php/."
     *
     * @param  list<BlueprintFirewallException>  $exceptions
     * @return list<string>
     */
    public static function summary(array $exceptions): array
    {
        $byPath = [];
        $bodies = [];

        foreach ($exceptions as $exception) {
            if ($exception->rule === null) {
                $bodies[] = "Doesn’t inspect the content of requests to {$exception->path}.";
            } else {
                $byPath[$exception->path][$exception->rule] = true;
            }
        }

        $lines = [];

        foreach ($byPath as $path => $rules) {
            $count = count($rules);
            $lines[] = 'Turns off '.($count === 1 ? 'firewall rule '.array_key_first($rules) : "{$count} firewall rules").($path === '/' ? '.' : " under {$path}.");
        }

        return [...$lines, ...$bodies];
    }
}
