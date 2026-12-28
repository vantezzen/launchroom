<?php

declare(strict_types=1);

namespace App\Actions\Domains;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Security\ProvisionBotCheckKeys;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Domains\DomainBotCheckData;
use App\Data\Domains\DomainHeaderData;
use App\Data\Domains\DomainPathData;
use App\Data\Domains\DomainRateLimitData;
use App\Data\Domains\DomainRateLimitRuleData;
use App\Data\Domains\DomainRedirectData;
use App\Data\Domains\DomainRoutingData;
use App\Data\Domains\RoutingServiceData;
use App\Enums\AuditAction;
use App\Enums\DomainKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\Domain;
use App\Models\ServiceInstance;
use App\Support\Audit\AuditNames;
use App\Support\Ingress\DomainPorts;
use App\Support\Ingress\PathTargets;
use App\Support\Ingress\RedirectTarget;
use App\Support\Ingress\RouteRules;
use App\Support\Protocol\Limits;
use Illuminate\Support\Facades\DB;

/**
 * Saves a custom domain's typed routing (D126-D128, docs/05 §5): a second
 * port, response headers, the IP allow-list, path rules to other services
 * of the environment, the rate limit (D147), bot protection (D158), or a
 * redirect domain's target. Everything is checked
 * by grammar here (App\Support\Ingress\RouteRules) and again by launchroomd
 * (rule 5). Applies at once, like any domain change (ApplyDomainRoutes).
 */
final readonly class UpdateDomainRouting
{
    public function __construct(
        private RecordAuditEvent $audit,
        private ApplyDomainRoutes $routes,
        private ProvisionBotCheckKeys $botCheckKeys,
    ) {}

    public function handle(Domain $domain, DomainRoutingData $data, AuditActor $actor): Domain
    {
        if ($domain->kind !== DomainKind::Custom || $domain->redirect_to !== null) {
            throw DomainRuleViolation::on('general', 'Routing is set on custom domains (a www redirect follows its domain).');
        }

        $instance = ServiceInstance::query()->whereKey($domain->service_instance_id)->firstOrFail();
        $redirect = $this->redirect($domain, $data);

        if ($redirect instanceof DomainRedirectData && ($data->targetPort !== null || $data->paths !== [] || $data->rateLimit instanceof DomainRateLimitData || $data->botCheck instanceof DomainBotCheckData)) {
            throw DomainRuleViolation::on('general', 'A redirect domain sends every request to its URL: it has no port, path rules, rate limit or bot protection.');
        }

        $values = [
            'redirect' => $redirect,
            'target_port' => $this->targetPort($instance, $data->targetPort),
            'headers' => $this->headers($data->headers),
            'allow_from' => $this->allowFrom($data->allowFrom),
            'paths' => $this->paths($instance, $data->paths),
            'rate_limit' => $this->rateLimit($data->rateLimit),
            'bot_check' => $this->botCheck($data->botCheck),
        ];

        return DB::transaction(function () use ($domain, $instance, $values, $actor): Domain {
            $locked = Domain::query()->whereKey($domain->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill($values)->save();

            // The team's bot check key exists before the first render that shows the check.
            if ($values['bot_check'] instanceof DomainBotCheckData) {
                $this->botCheckKeys->handle($domain->team_id);
            }

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DomainRoutingChanged,
                actor: $actor,
                teamId: $domain->team_id,
                subjectType: 'domain',
                subjectId: $domain->public_id,
                // Names and counts only: header values may carry tokens (CSP nonces, keys).
                meta: [
                    ...AuditNames::domain($domain),
                    'hostname' => $domain->hostname,
                    'redirect' => $values['redirect']?->url,
                    'targetPort' => $values['target_port'],
                    'headers' => array_map(static fn (DomainHeaderData $header): string => $header->name, $values['headers'] ?? []),
                    'allowFrom' => count($values['allow_from'] ?? []),
                    'paths' => array_map(static fn (DomainPathData $path): string => $path->prefix, $values['paths'] ?? []),
                    'rateLimit' => $values['rate_limit']?->mode->value,
                    'rateLimitRules' => count($values['rate_limit']->rules ?? []),
                    'rateLimitExcept' => count($values['rate_limit']->except ?? []),
                    'botCheck' => $values['bot_check']?->mode->value,
                    'botCheckExcept' => count($values['bot_check']->except ?? []),
                ],
            ));

            $this->routes->handle($instance, $actor, "Changed the routing of {$domain->hostname}");

            return $locked;
        });
    }

    private function redirect(Domain $domain, DomainRoutingData $data): ?DomainRedirectData
    {
        if (! $domain->redirects()) {
            if ($data->redirect instanceof DomainRedirectData) {
                throw DomainRuleViolation::on('redirect.url', 'This domain serves the app. Add a separate domain to redirect.');
            }

            return null;
        }

        if (! $data->redirect instanceof DomainRedirectData) {
            throw DomainRuleViolation::on('redirect.url', 'Enter the address to redirect to.');
        }

        return RedirectTarget::checked($data->redirect, $domain->hostname);
    }

    private function targetPort(ServiceInstance $instance, ?int $port): ?int
    {
        if ($port === null || $port === DomainPorts::main($instance)) {
            return null;
        }

        if (! in_array($port, DomainPorts::for($instance), true)) {
            throw DomainRuleViolation::on('targetPort', "Port {$port} isn’t one this service declares or its image exposes.");
        }

        return $port;
    }

    /**
     * @param  list<DomainHeaderData>  $headers
     * @return list<DomainHeaderData>|null
     */
    private function headers(array $headers): ?array
    {
        if (count($headers) > Limits::ROUTE_HEADERS) {
            throw DomainRuleViolation::on('headers', 'A domain sets at most '.Limits::ROUTE_HEADERS.' headers.');
        }

        $out = [];
        $seen = [];

        foreach ($headers as $i => $header) {
            $name = RouteRules::headerName($header->name);

            if ($name === null) {
                throw DomainRuleViolation::on("headers.{$i}.name", RouteRules::deniedHeader(trim($header->name))
                    ? trim($header->name).' is set by launchroom or the app, not here.'
                    : 'Use letters, digits and dashes (up to 64).');
            }

            if (isset($seen[strtolower($name)])) {
                throw DomainRuleViolation::on("headers.{$i}.name", "{$name} is in the list twice.");
            }

            $value = RouteRules::headerValue($header->value ?? '');

            if ($value === null) {
                throw DomainRuleViolation::on("headers.{$i}.value", 'Values can’t contain { or } or line breaks (up to 1,024 characters).');
            }

            $seen[strtolower($name)] = true;
            $out[] = new DomainHeaderData($name, $value);
        }

        return $out === [] ? null : $out;
    }

    /**
     * @param  list<string>  $ranges
     * @return list<string>|null
     */
    private function allowFrom(array $ranges): ?array
    {
        if (count($ranges) > Limits::ROUTE_ALLOW_FROM) {
            throw DomainRuleViolation::on('allowFrom', 'At most '.Limits::ROUTE_ALLOW_FROM.' addresses or ranges.');
        }

        $out = [];

        foreach ($ranges as $i => $range) {
            $canonical = RouteRules::allowedRange($range);

            if ($canonical === null) {
                throw DomainRuleViolation::on("allowFrom.{$i}", 'Enter an address or range such as 203.0.113.7 or 2001:db8::/48 (IPv4 no wider than /8, IPv6 no wider than /32).');
            }

            $out[$canonical] = true;
        }

        return $out === [] ? null : array_keys($out);
    }

    /**
     * @param  list<DomainPathData>  $paths
     * @return list<DomainPathData>|null
     */
    private function paths(ServiceInstance $instance, array $paths): ?array
    {
        if ($paths === []) {
            return null;
        }

        if (count($paths) > Limits::ROUTE_PATHS) {
            throw DomainRuleViolation::on('paths', 'A domain has at most '.Limits::ROUTE_PATHS.' path rules.');
        }

        $targets = array_map(static fn (RoutingServiceData $target): string => $target->id, PathTargets::for($instance));
        $out = [];
        $seen = [];

        foreach ($paths as $i => $path) {
            $prefix = RouteRules::pathPrefix($path->prefix);

            if ($prefix === null) {
                throw DomainRuleViolation::on("paths.{$i}.prefix", 'Start with / and use letters, digits, dots, dashes, underscores and tildes, such as /api.');
            }

            // Caddy matches paths case-insensitively.
            if (isset($seen[strtolower($prefix)])) {
                throw DomainRuleViolation::on("paths.{$i}.prefix", "{$prefix} is in the list twice.");
            }

            if (! in_array($path->service, $targets, true)) {
                throw DomainRuleViolation::on("paths.{$i}.service", 'Choose another web service of this environment.');
            }

            $seen[strtolower($prefix)] = true;
            $out[] = new DomainPathData($prefix, $path->service, $path->strip);
        }

        usort($out, static fn (DomainPathData $a, DomainPathData $b): int => [strlen($b->prefix), $a->prefix] <=> [strlen($a->prefix), $b->prefix]);

        return $out;
    }

    /**
     * The rate limit (D147): 1 to 8 rules, each a whole-domain or path
     * prefix rule with a count and window in the protocol's bounds, the
     * same rule at most once; up to 16 excluded path prefixes.
     */
    private function rateLimit(?DomainRateLimitData $limit): ?DomainRateLimitData
    {
        if (! $limit instanceof DomainRateLimitData) {
            return null;
        }

        if ($limit->rules === []) {
            throw DomainRuleViolation::on('rateLimit.rules', 'Add a rule, or turn the rate limit off.');
        }

        if (count($limit->rules) > Limits::RATE_LIMIT_RULES) {
            throw DomainRuleViolation::on('rateLimit.rules', 'A domain has at most '.Limits::RATE_LIMIT_RULES.' rate limit rules.');
        }

        $rules = [];
        $seen = [];

        foreach ($limit->rules as $i => $rule) {
            $prefix = null;

            // Empty or "/": every request of the domain.
            if ($rule->prefix !== null && ! in_array(trim($rule->prefix), ['', '/'], true)) {
                $prefix = RouteRules::pathPrefix($rule->prefix);

                if ($prefix === null) {
                    throw DomainRuleViolation::on("rateLimit.rules.{$i}.prefix", 'Start with / and use letters, digits, dots, dashes, underscores and tildes, such as /login.');
                }
            }

            if ($rule->requests < 1 || $rule->requests > Limits::RATE_LIMIT_REQUESTS) {
                throw DomainRuleViolation::on("rateLimit.rules.{$i}.requests", 'Allow 1 to '.number_format(Limits::RATE_LIMIT_REQUESTS).' requests.');
            }

            if ($rule->windowSeconds < 1 || $rule->windowSeconds > Limits::RATE_LIMIT_WINDOW_SECONDS) {
                throw DomainRuleViolation::on("rateLimit.rules.{$i}.windowSeconds", 'Choose a window from 1 second to 1 hour.');
            }

            $key = strtolower($prefix ?? '').'|'.$rule->requests.'|'.$rule->windowSeconds;

            if (isset($seen[$key])) {
                throw DomainRuleViolation::on("rateLimit.rules.{$i}", 'This rule is in the list twice.');
            }

            $seen[$key] = true;
            $rules[] = new DomainRateLimitRuleData($rule->requests, $rule->windowSeconds, $prefix);
        }

        if (count($limit->except) > Limits::RATE_LIMIT_EXCEPT) {
            throw DomainRuleViolation::on('rateLimit.except', 'At most '.Limits::RATE_LIMIT_EXCEPT.' excluded paths.');
        }

        $except = [];

        foreach ($limit->except as $i => $path) {
            $prefix = RouteRules::pathPrefix($path);

            if ($prefix === null) {
                throw DomainRuleViolation::on("rateLimit.except.{$i}", 'Start with / and use letters, digits, dots, dashes, underscores and tildes, such as /health.');
            }

            if (in_array($prefix, $except, true)) {
                throw DomainRuleViolation::on("rateLimit.except.{$i}", "{$prefix} is in the list twice.");
            }

            $except[] = $prefix;
        }

        return new DomainRateLimitData($limit->mode, $rules, $except);
    }

    /**
     * Bot protection (D158): a mode and up to 16 excluded path prefixes,
     * each at most once.
     */
    private function botCheck(?DomainBotCheckData $check): ?DomainBotCheckData
    {
        if (! $check instanceof DomainBotCheckData) {
            return null;
        }

        if (count($check->except) > Limits::BOT_CHECK_EXCEPT) {
            throw DomainRuleViolation::on('botCheck.except', 'At most '.Limits::BOT_CHECK_EXCEPT.' excluded paths.');
        }

        $except = [];

        foreach ($check->except as $i => $path) {
            $prefix = RouteRules::pathPrefix($path);

            if ($prefix === null) {
                throw DomainRuleViolation::on("botCheck.except.{$i}", 'Start with / and use letters, digits, dots, dashes, underscores and tildes, such as /webhooks.');
            }

            if (in_array($prefix, $except, true)) {
                throw DomainRuleViolation::on("botCheck.except.{$i}", "{$prefix} is in the list twice.");
            }

            $except[] = $prefix;
        }

        return new DomainBotCheckData($check->mode, $except);
    }
}
