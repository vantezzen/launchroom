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
 * through), every exception needs a path prefix below `/` (a template never
 * turns a rule off for a whole service), canonical (no `//`, `.` or `..`
 * segments), at most 16 per service. Pure.
 */
final class FirewallExceptionRules
{
    public const int MAX_PER_SERVICE = 16;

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

            $key = $exception->rule.' '.$exception->path;

            if (isset($seen[$key])) {
                $errors[] = "the firewall exception for rule {$exception->rule} under {$exception->path} is listed twice.";
            }

            $seen[$key] = true;
        }

        return $errors;
    }

    /** Why one exception isn't allowed, or null. */
    public static function error(int $rule, string $path): ?string
    {
        if ($rule < Limits::WAF_EXCLUDABLE_MIN || $rule > Limits::WAF_EXCLUDABLE_MAX || ! CrsRules::isKnown($rule)) {
            return "rule {$rule} isn’t a detection rule of the web firewall (".Limits::WAF_EXCLUDABLE_MIN.'–'.Limits::WAF_EXCLUDABLE_MAX.').';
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

        foreach ($exceptions as $exception) {
            $byPath[$exception->path][$exception->rule] = true;
        }

        $lines = [];

        foreach ($byPath as $path => $rules) {
            $count = count($rules);
            $lines[] = 'Turns off '.($count === 1 ? 'firewall rule '.array_key_first($rules) : "{$count} firewall rules")." under {$path}.";
        }

        return $lines;
    }
}
