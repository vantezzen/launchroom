<?php

declare(strict_types=1);

namespace App\Queries\Traces;

use App\Data\Traces\TraceFindData;
use App\Data\Traces\TraceFindEventData;
use App\Models\Domain;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\Security\SecurityServiceRefs;
use App\Support\Links;
use App\Support\Metrics\Cast;
use App\Support\Protocol\Grammar;
use App\Support\Traces\RequestPath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * "Find a recent request" (docs/23 §6). Nothing per request is stored (the
 * ray lives in the response), so this answers what can be answered for an
 * address and a time: which of the team's services answers at the host
 * (through its domains, team-scoped and checked with View), its logs in
 * the window, the requests the web firewall recorded for the path then
 * (each with its request id for the logs), and a `curl` command whose
 * output carries a fresh ray. Input is parsed and validated here; nothing
 * the member typed reaches SQL except as a bound value.
 */
final readonly class FindRecentRequest
{
    /** Firewall entries listed at most. */
    public const int EVENTS = 10;

    /** Minutes searched on each side of a given time. */
    public const int AROUND_MINUTES = 5;

    /** Minutes searched back from now without a time. */
    public const int RECENT_MINUTES = 60;

    /** Seconds of logs on each side of a firewall entry. */
    private const int LOG_WINDOW_SECONDS = 60;

    /**
     * Null when $url isn't an address (no valid host name or path); the page
     * then asks for one.
     */
    public function handle(string $url, ?CarbonImmutable $at, Team $team, User $user, ?CarbonImmutable $now = null): ?TraceFindData
    {
        $address = self::parse($url);

        if ($address === null) {
            return null;
        }

        [$host, $path, $raw] = $address;
        $now ??= CarbonImmutable::now();
        $from = $at instanceof CarbonImmutable ? $at->subMinutes(self::AROUND_MINUTES) : $now->subMinutes(self::RECENT_MINUTES);
        $to = $at instanceof CarbonImmutable ? $at->addMinutes(self::AROUND_MINUTES) : $now;
        $instance = $this->instance($team, $user, $host);

        return new TraceFindData(
            address: $host.$raw,
            host: $host,
            path: $raw,
            service: $instance instanceof ServiceInstance ? SecurityServiceRefs::ref($instance) : null,
            from: $from->utc()->toIso8601String(),
            to: $to->utc()->toIso8601String(),
            around: $at instanceof CarbonImmutable,
            logsHref: $instance instanceof ServiceInstance ? Links::logs($instance->environment, $instance, null, $from, $to) : null,
            firewall: $instance instanceof ServiceInstance ? $this->firewall($instance, $path, $from, $to) : [],
            command: "curl -sI 'https://{$host}{$raw}'",
        );
    }

    /**
     * `shop.example.com/checkout?x=1` or `https://Shop.Example.com/checkout`
     * → [host, normalised path, the typed path cleaned for the command].
     * The cleaned path keeps only URL characters that need no quoting
     * inside single quotes, so the command is always safe to paste.
     *
     * @return array{string, string, string}|null
     */
    public static function parse(string $url): ?array
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 2048) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return null;
        }

        $host = rtrim(strtolower($parts['host'] ?? ''), '.');

        if ($host === '' || strlen($host) > 253 || preg_match(Grammar::HOSTNAME, $host) !== 1) {
            return null;
        }

        $typed = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $raw = preg_replace('#[^A-Za-z0-9._~!$&()*+,;=:@%/-]#', '', $typed) ?? '/';
        $raw = str_starts_with($raw, '/') ? substr($raw, 0, 512) : '/';
        $path = RequestPath::normalise($raw);

        return $path === null ? null : [$host, $path, $raw];
    }

    /** The service the host belongs to, when it's the team's and the member may see it. */
    private function instance(Team $team, User $user, string $host): ?ServiceInstance
    {
        $domain = Domain::query()
            ->where('team_id', $team->id)
            ->where('hostname', $host)
            ->with(['serviceInstance.service', 'serviceInstance.environment.project'])
            ->first();
        $instance = $domain?->serviceInstance;

        return $instance instanceof ServiceInstance && $instance->team_id === $team->id && Gate::forUser($user)->allows('view', $instance)
            ? $instance
            : null;
    }

    /**
     * What the firewall recorded for the path (or anything under it) in the
     * window, newest first. `/` matches every path.
     *
     * @return list<TraceFindEventData>
     */
    private function firewall(ServiceInstance $instance, string $path, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $prefix = rtrim($path, '/');

        return array_values(DB::table('waf_events')
            ->where('service_instance_id', $instance->id)
            ->whereBetween('at', [$from->toIso8601String(), $to->toIso8601String()])
            ->when($prefix !== '', static fn (Builder $q) => $q->where(static fn (Builder $w) => $w
                ->where('path', $path)
                ->orWhere('path', $prefix)
                ->orWhereLike('path', addcslashes($prefix, '\\%_').'/%', caseSensitive: true)))
            ->orderByDesc('at')
            ->limit(self::EVENTS)
            ->get(['at', 'action', 'method', 'path', 'reference'])
            ->map(static function (object $row) use ($instance): TraceFindEventData {
                $at = CarbonImmutable::parse(Cast::string($row->at ?? null))->utc();
                $reference = Cast::string($row->reference ?? null);

                return new TraceFindEventData(
                    at: $at->format('Y-m-d\TH:i:s.v\Z'),
                    action: Cast::string($row->action ?? null) === 'detected' ? 'detected' : 'blocked',
                    method: Cast::string($row->method ?? null),
                    path: Cast::string($row->path ?? null),
                    requestId: $reference,
                    logsHref: Links::logs($instance->environment, $instance, $reference, $at->subSeconds(self::LOG_WINDOW_SECONDS), $at->addSeconds(self::LOG_WINDOW_SECONDS)),
                );
            })
            ->all());
    }
}
