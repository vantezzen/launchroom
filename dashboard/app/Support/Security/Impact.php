<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Enums\Security\ImpactClass;

/**
 * Weakness types (CWE) to what an attacker could do (D140, docs/22 §5.2
 * rule A8). An advisory group takes the most serious class any of its CWEs
 * maps to; CWEs that aren't listed (CWE-20 "improper input validation",
 * NVD's "noinfo") say nothing about impact, so a group with only those is
 * `Unknown`. Pure.
 */
final class Impact
{
    /** @var array<value-of<ImpactClass>, list<string>> */
    private const array CWES = [
        'code_execution' => ['CWE-77', 'CWE-78', 'CWE-88', 'CWE-94', 'CWE-95', 'CWE-96', 'CWE-97', 'CWE-502', 'CWE-434', 'CWE-917', 'CWE-1336'],
        'database_access' => ['CWE-89', 'CWE-564', 'CWE-943'],
        'access_bypass' => ['CWE-269', 'CWE-284', 'CWE-285', 'CWE-287', 'CWE-288', 'CWE-290', 'CWE-306', 'CWE-347', 'CWE-639', 'CWE-862', 'CWE-863', 'CWE-1390'],
        'server_requests' => ['CWE-918'],
        'file_read' => ['CWE-22', 'CWE-23', 'CWE-35', 'CWE-36', 'CWE-73', 'CWE-98', 'CWE-552', 'CWE-611'],
        'data_disclosure' => ['CWE-200', 'CWE-201', 'CWE-209', 'CWE-359', 'CWE-532'],
        'request_smuggling' => ['CWE-444', 'CWE-113'],
        'object_tampering' => ['CWE-915', 'CWE-1321'],
        'cache_poisoning' => ['CWE-349', 'CWE-524', 'CWE-525'],
        'script_injection' => ['CWE-79', 'CWE-80', 'CWE-116'],
        'open_redirect' => ['CWE-601'],
        'denial_of_service' => ['CWE-400', 'CWE-401', 'CWE-404', 'CWE-405', 'CWE-407', 'CWE-409', 'CWE-674', 'CWE-770', 'CWE-776', 'CWE-789', 'CWE-834', 'CWE-835', 'CWE-1333'],
    ];

    /**
     * The most serious class of the given CWEs; `Unknown` without a mapped one.
     *
     * @param  list<string>  $cweIds
     */
    public static function classify(array $cweIds): ImpactClass
    {
        return self::classes($cweIds)[0] ?? ImpactClass::Unknown;
    }

    /**
     * Every mapped class of the given CWEs, most serious first.
     *
     * @param  list<string>  $cweIds
     * @return list<ImpactClass>
     */
    public static function classes(array $cweIds): array
    {
        $ids = array_map(strtoupper(...), $cweIds);
        $classes = [];

        foreach (self::CWES as $class => $cwes) {
            if (array_intersect($cwes, $ids) !== []) {
                $classes[] = ImpactClass::from($class);
            }
        }

        return $classes;
    }
}
