<?php

declare(strict_types=1);

namespace App\Support\Ingress;

use App\Data\Domains\DomainRedirectData;
use App\Exceptions\DomainRuleViolation;

/**
 * The target of a redirect domain (D126), checked the same way when a
 * domain is added and when its routing changes.
 */
final class RedirectTarget
{
    /**
     * A redirect target by grammar that doesn't point back at the domain
     * itself (or its www twin), which would loop.
     */
    public static function checked(DomainRedirectData $redirect, string $hostname): DomainRedirectData
    {
        $url = RouteRules::redirectUrl($redirect->url, $redirect->keepPath);

        if ($url === null && $redirect->keepPath && str_contains($redirect->url, '?')) {
            throw DomainRuleViolation::on('redirect.url', 'With Keep the path on, the visitor’s own query is added, so the address can’t have a ? part.');
        }

        if ($url === null) {
            throw DomainRuleViolation::on('redirect.url', 'Enter a full address such as https://example.com/new, without { or }.');
        }

        $target = RouteRules::redirectHost($url);

        if ($target === $hostname || $target === 'www.'.$hostname || 'www.'.$target === $hostname) {
            throw DomainRuleViolation::on('redirect.url', 'It points back at this domain, so visitors would loop. Use another domain.');
        }

        if (! in_array($redirect->status, DomainRedirectData::STATUSES, true)) {
            throw DomainRuleViolation::on('redirect.status', 'Choose a permanent (301) or method-keeping (308) redirect.');
        }

        return new DomainRedirectData($url, $redirect->status, $redirect->keepPath);
    }
}
