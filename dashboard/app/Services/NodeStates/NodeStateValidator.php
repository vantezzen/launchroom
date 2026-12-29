<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Services\DeploySettings;
use App\Data\Services\ScheduleSettings;
use App\Enums\Storage\ClaimMode;
use App\Enums\Storage\StorageKind;
use App\Support\Cron\CronGrammar;
use App\Support\Images\RegistryLayout;
use App\Support\Ingress\RouteRules;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use App\Support\Protocol\NfsAddress;
use App\Support\Protocol\StorageMounts;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use RuntimeException;

/**
 * Checks a rendered NodeState before it is signed and stored (docs/03 §5,
 * protocol/README.md "The dashboard's renderer must enforce the same
 * rules"). One invalid document is refused whole by launchroomd, which then
 * keeps converging to its previous state: everything on that server stalls.
 * So the dashboard never publishes one.
 *
 * Two layers:
 * - the Go-generated JSON Schema (grammar, ranges, required fields);
 * - a port of the Go `NodeState.Validate()` cross-reference rules the schema
 *   can't express (daemon/internal/state/nodestate.go): unique ids, names,
 *   subnets, hosts and mesh ports; references to declared networks, volumes
 *   and workloads; upstream and protection rules; drain/health/publish
 *   pairing; clean mount targets; the policy floor's name prefixes.
 *
 * Problems are {@see NodeStateProblem} records with paths in the Go
 * validator's syntax (`workloads[2].networks[0].network`), at most 25 like the
 * daemon. protocol/fixtures/v1/invalid holds the shared negative cases both
 * validators must refuse with the same paths.
 */
final class NodeStateValidator
{
    private const int MAX_PROBLEMS = 25;

    private static ?Validator $schema = null;

    /** @var list<NodeStateProblem> */
    private array $problems = [];

    /** @var array<string, true> */
    private array $seen = [];

    /**
     * The top-level list entry being checked: problems found meanwhile belong to it.
     *
     * @var array{string, int}|null
     */
    private ?array $at = null;

    /**
     * @return list<NodeStateProblem> empty when the document is valid
     */
    public function problems(string $json): array
    {
        $this->problems = [];
        $this->seen = [];
        $this->at = null;

        try {
            $object = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [new NodeStateProblem('document', 'not valid JSON: '.$e->getMessage())];
        }

        $this->schemaProblems($object);

        if (is_array($document)) {
            $this->semanticProblems($document);
        }

        return $this->problems;
    }

    private function schemaProblems(mixed $object): void
    {
        $result = $this->schemaValidator()->validate($object, 'https://launchroom.vantezzen.io/schema/v1/node-state.json');
        $error = $result->error();

        if (! $error instanceof ValidationError) {
            return;
        }

        foreach ((new ErrorFormatter)->format($error) as $pointer => $messages) {
            foreach ((array) $messages as $message) {
                [$path, $at] = $this->pointerToPath((string) $pointer);
                $this->at = $at;
                $this->add($path, is_string($message) ? $message : 'is invalid');
                $this->at = null;
            }
        }
    }

    private function schemaValidator(): Validator
    {
        if (! self::$schema instanceof Validator) {
            $path = rtrim(config()->string('launchroom.protocol.schema_path'), '/').'/';

            if (! is_file($path.'node-state.json')) {
                // Fail closed: without the contract nothing is published.
                throw new RuntimeException("Protocol schemas not found at {$path} (launchroom.protocol.schema_path).");
            }

            $validator = new Validator;
            $validator->resolver()?->registerPrefix('https://launchroom.vantezzen.io/schema/v1/', $path);
            $validator->setMaxErrors(self::MAX_PROBLEMS);
            self::$schema = $validator;
        }

        return self::$schema;
    }

    /**
     * @param  array<array-key, mixed>  $doc
     */
    private function semanticProblems(array $doc): void
    {
        $networks = $this->list($doc['networks'] ?? []);
        $volumes = $this->list($doc['volumes'] ?? []);
        $workloads = $this->list($doc['workloads'] ?? []);
        $routes = $this->list($doc['routes'] ?? []);
        $ambassadors = $this->list($doc['ambassadors'] ?? []);
        $deletes = $this->list($doc['deleteVolumes'] ?? []);

        $netIds = [];
        $netNames = [];
        $subnets = [];

        foreach ($networks as $i => $network) {
            $this->at = ['networks', $i];
            $id = $this->str($network['id'] ?? null);
            $name = $this->str($network['name'] ?? null);

            if (isset($netIds[$id])) {
                $this->add("networks[{$i}].id", "duplicate network id {$id}");
            }

            $netIds[$id] = true;
            $this->unique('networks.name', $i, $name, $netNames);
            $this->unique('networks.subnet', $i, $this->str($network['subnet'] ?? null), $subnets);

            if (! str_starts_with($name, Grammar::NETWORK_PREFIX)) {
                $this->add("networks[{$i}].name", "network {$name} is not an environment network (".Grammar::NETWORK_PREFIX.'…)');
            }

            if (! $this->canonicalSubnet($this->str($network['subnet'] ?? null))) {
                $this->add("networks[{$i}].subnet", 'is not a canonical IPv4 prefix between /8 and /30');
            }
        }

        $storages = $this->storages($this->list($doc['storages'] ?? []));
        $volIds = [];
        $volNames = [];
        /** @var array<string, string> $volServices shared volumes (D73): volume id => the service it belongs to */
        $volServices = [];

        foreach ($volumes as $i => $volume) {
            $this->at = ['volumes', $i];
            $id = $this->str($volume['id'] ?? null);
            $name = $this->str($volume['name'] ?? null);

            if (isset($volIds[$id])) {
                $this->add("volumes[{$i}].id", "duplicate volume id {$id}");
            }

            $volIds[$id] = true;
            $this->unique('volumes.name', $i, $name, $volNames);

            if (isset($volume['service']) && is_string($volume['service']) && $volume['service'] !== '') {
                $volServices[$id] = $volume['service'];
            }

            if (isset($volume['storage']) && ! isset($storages[$this->str($volume['storage'])])) {
                $this->add("volumes[{$i}].storage", 'references an unknown storage');
            }

            if (! str_starts_with($name, Grammar::VOLUME_PREFIX)) {
                $this->add("volumes[{$i}].name", "volume {$name} is not a workload volume (".Grammar::VOLUME_PREFIX.'…)');
            }
        }

        $this->claims($doc, $volumes, $volNames, $storages);
        $this->sharedClaims($volumes, $workloads);
        $this->at = null;

        $wlIds = [];
        $meshPorts = [];
        $volumeOwners = [];

        foreach ($workloads as $i => $workload) {
            $this->at = ['workloads', $i];
            $this->workload($i, $workload, $netIds, $volIds, $volumeOwners, $volServices);
            $this->unique('workloads.id', $i, $this->str($workload['id'] ?? null), $wlIds);

            $mesh = $workload['publishOnMesh'] ?? null;

            if (is_array($mesh)) {
                $this->unique('workloads.publishOnMesh.port', $i, $this->str($mesh['port'] ?? null), $meshPorts);

                // Private ports (D137) share the server's mesh port space.
                foreach ($this->list($mesh['extra'] ?? []) as $extra) {
                    $this->unique('workloads.publishOnMesh.port', $i, $this->str($extra['port'] ?? null), $meshPorts);
                }
            }
        }

        // Request-path crons (D139): ids unique with the workloads', never
        // their own target, a path on the app, launchroomd's cron grammar.
        foreach ($this->list($doc['cronRequests'] ?? []) as $i => $cron) {
            $this->at = ['cronRequests', $i];
            $p = "cronRequests[{$i}]";
            $this->unique('workloads.id', count($workloads) + $i, $this->str($cron['id'] ?? null), $wlIds);

            if ($this->str($cron['target'] ?? null) === $this->str($cron['service'] ?? null)) {
                $this->add("{$p}.target", 'must differ from service');
            }

            if (str_starts_with($this->str($cron['path'] ?? null), '//')) {
                $this->add("{$p}.path", 'must not start with //');
            }

            $schedule = is_array($cron['schedule'] ?? null) ? $cron['schedule'] : [];

            if (($problem = CronGrammar::error($this->str($schedule['cron'] ?? null))) !== null) {
                $this->add("{$p}.schedule.cron", $problem);
            }

            if (CronGrammar::timeZoneError($this->str($schedule['timeZone'] ?? null)) !== null) {
                $this->add("{$p}.schedule.timeZone", 'unknown time zone "'.$this->str($schedule['timeZone'] ?? null).'"');
            }
        }

        $listeners = [];

        $this->at = null;

        foreach ($ambassadors as $i => $ambassador) {
            $network = $this->str($ambassador['network'] ?? null);

            if (! isset($netIds[$network])) {
                $this->add("ambassadors[{$i}].network", "references unknown network {$network}");
            }

            $this->unique('ambassadors', $i, $network.'|'.$this->str($ambassador['alias'] ?? null).'|'.$this->str($ambassador['port'] ?? null), $listeners);
            $seenUpstreams = [];

            foreach ($this->strings($ambassador['upstreams'] ?? []) as $j => $upstream) {
                $this->unique("ambassadors[{$i}].upstreams", $j, $upstream, $seenUpstreams);
            }
        }

        // Static sites (D149, Go StaticSiteSpec.validate): content-addressed
        // app images of launchroom's registry, unique.
        $siteIds = [];

        foreach ($this->list($doc['staticSites'] ?? []) as $i => $site) {
            $this->at = ['staticSites', $i];
            $id = $this->str($site['id'] ?? null);
            $image = $this->str($site['image'] ?? null);
            $this->unique('staticSites.id', $i, $id, $siteIds);

            if ($image !== '' && StaticSiteSpec::idFor($image, $this->str($site['root'] ?? null)) !== $id) {
                $this->add("staticSites[{$i}].id", 'is not the id of this image and root');
            }

            if (! str_starts_with($image, RegistryLayout::appsPrefix())) {
                $this->add("staticSites[{$i}].image", 'must be an app image in launchroom\'s registry ('.RegistryLayout::appsPrefix().'…)');
            }
        }

        /** @var list<array<string, mixed>> $mirrors */
        $mirrors = $this->list($doc['bucketMirrors'] ?? []);
        /** @var list<array<string, mixed>> $workloadDocs */
        $workloadDocs = $workloads;
        $this->bucketMirrors($mirrors, $workloadDocs, $this->str($doc['serverId'] ?? null));

        $routeIds = [];
        $hosts = [];
        $hostIndex = 0;

        foreach ($routes as $i => $route) {
            $this->at = ['routes', $i];
            $this->route($i, $route, $wlIds);
            $this->routeStatic("routes[{$i}]", $route, $siteIds);
            $this->routeAssets("routes[{$i}]", $route, $siteIds);
            $this->unique('routes.id', $i, $this->str($route['id'] ?? null), $routeIds);

            // Like Go: the index is the host's position in all routes' hosts.
            foreach ($this->strings($route['hosts'] ?? []) as $host) {
                $this->unique('routes.hosts', $hostIndex++, $host, $hosts);
            }
        }

        $this->at = null;

        $certStorage = is_array($doc['system'] ?? null) && is_array($doc['system']['certStorage'] ?? null) ? $doc['system']['certStorage'] : null;

        if ($certStorage !== null) {
            $allowFrom = $this->strings($certStorage['allowFrom'] ?? []);

            if ($allowFrom !== [] && ($certStorage['serveOnMesh'] ?? false) !== true) {
                $this->add('system.certStorage.allowFrom', 'is only allowed with serveOnMesh');
            }

            $seenFrom = [];

            foreach ($allowFrom as $i => $ip) {
                $this->unique('system.certStorage.allowFrom', $i, $ip, $seenFrom);
            }
        }

        // The watchdog's fallback channel: an email channel names its mail server, the others none.
        $fallback = is_array($doc['system'] ?? null) && is_array($doc['system']['watchdog'] ?? null) && is_array($doc['system']['watchdog']['fallback'] ?? null)
            ? $doc['system']['watchdog']['fallback'] : null;

        if ($fallback !== null && (($fallback['kind'] ?? null) === 'email') !== isset($fallback['smtp'])) {
            $this->add('system.watchdog.fallback.smtp', ($fallback['kind'] ?? null) === 'email' ? 'is required for email' : 'is only valid for email');
        }

        $linkProbe = is_array($doc['system'] ?? null) && is_array($doc['system']['linkProbe'] ?? null) ? $doc['system']['linkProbe'] : null;

        if ($linkProbe !== null) {
            $peers = $this->list($linkProbe['peers'] ?? []);

            if ($peers !== [] && ($linkProbe['enabled'] ?? false) !== true) {
                $this->add('system.linkProbe.peers', 'are only allowed when enabled');
            }

            $seenIds = [];
            $seenIps = [];

            foreach ($peers as $i => $peer) {
                $id = $this->str($peer['serverId'] ?? null);

                if ($id === $this->str($doc['serverId'] ?? null)) {
                    $this->add("system.linkProbe.peers[{$i}].serverId", 'must not be this server');
                }

                $this->unique('system.linkProbe.peers.serverId', $i, $id, $seenIds);
                $this->unique('system.linkProbe.peers.ipv4', $i, $this->str($peer['ipv4'] ?? null), $seenIps);
            }
        }

        $fwPorts = [];

        foreach ($this->list(is_array($doc['firewall'] ?? null) ? ($doc['firewall']['meshAllow'] ?? []) : []) as $i => $rule) {
            $this->unique('firewall.meshAllow.port', $i, $this->str($rule['port'] ?? null), $fwPorts);
            $seenFrom = [];

            foreach ($this->strings($rule['from'] ?? []) as $j => $ip) {
                $this->unique("firewall.meshAllow[{$i}].from", $j, $ip, $seenFrom);
            }
        }

        $deleteIds = [];
        $deleteNames = [];

        foreach ($deletes as $i => $delete) {
            $this->at = ['deleteVolumes', $i];
            $id = $this->str($delete['id'] ?? null);
            $name = $this->str($delete['name'] ?? null);

            // An old copy shares the id of the volume in use, never its name (D170).
            $copy = ($delete['copy'] ?? false) === true;

            if ((isset($volIds[$id]) && ! $copy) || isset($volNames[$name])) {
                $this->add("deleteVolumes[{$i}]", "volume {$id} is still declared in volumes");
            }

            if (! str_starts_with($name, Grammar::VOLUME_PREFIX)) {
                $this->add("deleteVolumes[{$i}].name", "volume {$name} is not a workload volume (".Grammar::VOLUME_PREFIX.'…)');
            }

            if (isset($delete['storage']) && ! isset($storages[$this->str($delete['storage'])])) {
                $this->add("deleteVolumes[{$i}].storage", 'references an unknown storage');
            }

            if (! $copy) {
                $this->unique('deleteVolumes.id', $i, $id, $deleteIds);
            }

            $this->unique('deleteVolumes.name', $i, $name, $deleteNames);
        }

        $this->at = null;

        if (is_array($doc['hibernation'] ?? null)) {
            $this->hibernation($this->list($doc['hibernation']['groups'] ?? []), $workloads, $routes);
        }
    }

    /**
     * The storages of the server (D170), as Go's StorageSpec.validate.
     *
     * @param  list<array<array-key, mixed>>  $storages
     * @return array<string, true> the declared ids
     */
    private function storages(array $storages): array
    {
        $ids = [];
        $uuids = [];
        $mounts = [];
        $shares = [];

        foreach ($storages as $i => $storage) {
            $this->at = ['storages', $i];
            $uuid = $this->str($storage['uuid'] ?? null);
            $mount = $this->str($storage['mountPoint'] ?? null);
            $disk = ($storage['kind'] ?? null) === StorageKind::Disk->value;
            $nfs = ($storage['kind'] ?? null) === StorageKind::Nfs->value;
            $this->unique('storages.id', $i, $this->str($storage['id'] ?? null), $ids);

            if ($disk && $uuid === '') {
                $this->add("storages[{$i}].uuid", 'is required for kind disk');
            }

            if (! $disk && $uuid !== '') {
                $this->add("storages[{$i}].uuid", 'is only valid for kind disk');
            }

            if (($disk || $nfs) && $mount !== '') {
                $this->add("storages[{$i}].mountPoint", 'is only valid for kind mount');
            }

            if (! $disk && ! $nfs && ! StorageMounts::allowed($mount)) {
                $this->add("storages[{$i}].mountPoint", 'is not a mount point a storage may use');
            }

            if ($disk && ! in_array($storage['filesystem'] ?? null, StorageMounts::DISK_FILESYSTEMS, true)) {
                $this->add("storages[{$i}].filesystem", 'must be ext4, xfs or btrfs for kind disk');
            }

            foreach ($nfs ? [] : ['host', 'port', 'allowPublic', 'exportPath', 'nfsVersion'] as $field) {
                if (isset($storage[$field])) {
                    $this->add("storages[{$i}].{$field}", 'is only valid for kind nfs');
                }
            }

            if ($nfs) {
                $host = $this->str($storage['host'] ?? null);
                $path = $this->str($storage['exportPath'] ?? null);

                if (! NfsAddress::validHost($host)) {
                    $this->add("storages[{$i}].host", 'is not an address network storage may have');
                }

                if (! NfsAddress::validPath($path)) {
                    $this->add("storages[{$i}].exportPath", 'is not a folder an NFS server can share');
                }

                if (! isset($storage['port'], $storage['nfsVersion'])) {
                    $this->add("storages[{$i}].port", 'and nfsVersion are required for kind nfs');
                }

                if (($storage['filesystem'] ?? null) !== NfsAddress::FILESYSTEM) {
                    $this->add("storages[{$i}].filesystem", 'must be nfs4 for kind nfs');
                }

                $this->unique('storages.host', count($shares), $host.' '.(is_int($storage['port'] ?? null) ? $storage['port'] : 0).' '.$path, $shares);
            }

            if ($uuid !== '') {
                $this->unique('storages.uuid', $i, $uuid, $uuids);
            }

            if ($mount !== '') {
                $this->unique('storages.mountPoint', $i, $mount, $mounts);
            }
        }

        return $ids;
    }

    /**
     * Who may use the data on shared storage (docs/03 §14.5, §14.8).
     *
     * @param  array<array-key, mixed>  $doc
     * @param  list<array<array-key, mixed>>  $volumes
     * @param  array<string, true>  $declaredNames
     * @param  array<string, true>  $storages
     */
    private function claims(array $doc, array $volumes, array $declaredNames, array $storages): void
    {
        $self = $this->str($doc['serverId'] ?? null);
        $declared = [];

        foreach ($volumes as $i => $volume) {
            $declared[$this->str($volume['id'] ?? null)] = true;
            $claim = $volume['claim'] ?? null;

            if (! is_array($claim)) {
                continue;
            }

            $this->at = ['volumes', $i];
            $p = "volumes[{$i}].claim";
            $shared = ($claim['mode'] ?? null) === ClaimMode::Shared->value;

            if (! isset($volume['storage'])) {
                $this->add($p, 'needs a storage');
            }

            if (isset($claim['takeoverFrom'])) {
                if ($claim['takeoverFrom'] === $self) {
                    $this->add("{$p}.takeoverFrom", 'is this server');
                }

                if ($shared) {
                    $this->add("{$p}.takeoverFrom", 'is not valid with mode shared');
                }
            }

            if ($shared && ($claim['database'] ?? false) === true) {
                $this->add("{$p}.database", 'is not valid with mode shared');
            }
        }

        $this->at = null;
        $gone = [];

        foreach ($this->strings($doc['goneServers'] ?? []) as $i => $id) {
            if ($id === $self) {
                $this->add("goneServers[{$i}]", 'is this server');
            }

            $this->unique('goneServers', $i, $id, $gone);
        }

        $names = [];

        foreach ($this->list($doc['takenOver'] ?? []) as $i => $taken) {
            $this->at = ['takenOver', $i];
            $name = $this->str($taken['name'] ?? null);

            if (isset($declared[$this->str($taken['volume'] ?? null)]) || isset($declaredNames[$name])) {
                $this->add("takenOver[{$i}].volume", 'is still declared on this server');
            }

            if (! isset($storages[$this->str($taken['storage'] ?? null)])) {
                $this->add("takenOver[{$i}].storage", 'references an unknown storage');
            }

            if ($this->str($taken['by'] ?? null) === $self) {
                $this->add("takenOver[{$i}].by", 'is this server');
            }

            $this->unique('takenOver.name', $i, $name, $names);
        }

        $this->at = null;
    }

    /**
     * Only an app's volume may be used by several servers: a database or a
     * Bucket expects to be the only writer of its files (docs/03 §14.5).
     *
     * @param  list<array<array-key, mixed>>  $volumes
     * @param  list<array<array-key, mixed>>  $workloads
     */
    private function sharedClaims(array $volumes, array $workloads): void
    {
        $shared = [];

        foreach ($volumes as $i => $volume) {
            if (is_array($volume['claim'] ?? null) && ($volume['claim']['mode'] ?? null) === ClaimMode::Shared->value) {
                $shared[$this->str($volume['id'] ?? null)] = $i;
            }
        }

        if ($shared === []) {
            return;
        }

        foreach ($workloads as $workload) {
            $what = match (true) {
                isset($workload['buckets']) => 'Bucket',
                isset($workload['walArchive']), isset($workload['meilisearch']), is_array($workload['stop'] ?? null) && ($workload['stop']['noInit'] ?? false) === true => 'database',
                default => null,
            };

            if ($what === null) {
                continue;
            }

            foreach ($this->list($workload['mounts'] ?? []) as $mount) {
                $i = $shared[$this->str($mount['volume'] ?? null)] ?? null;

                if ($i !== null) {
                    $this->at = ['volumes', $i];
                    $this->add("volumes[{$i}].claim.mode", "can't be shared: workload {$this->str($workload['id'] ?? null)} is a {$what}");
                }
            }
        }
    }

    /**
     * Go HibernationSpec.validate (docs/24 §4.1): unique keys, a service in
     * one group, an environment group's key is its environment, a service
     * group has one member, members never publish on the mesh, and a route
     * that reaches a member reaches only members of that group.
     *
     * @param  list<array<array-key, mixed>>  $groups
     * @param  list<array<array-key, mixed>>  $workloads
     * @param  list<array<array-key, mixed>>  $routes
     */
    private function hibernation(array $groups, array $workloads, array $routes): void
    {
        $keys = [];
        /** @var array<string, string> $groupOf "environment|service" => group key */
        $groupOf = [];

        foreach ($groups as $i => $group) {
            $p = "hibernation.groups[{$i}]";
            $key = $this->str($group['key'] ?? null);
            $environment = $this->str($group['environment'] ?? null);
            $members = $this->list($group['members'] ?? []);

            if (str_starts_with($key, 'env_') && $key !== $environment) {
                $this->add("{$p}.environment", 'must equal the key of an environment group');
            }

            if (str_starts_with($key, 'sin_') && count($members) !== 1) {
                $this->add("{$p}.members", 'a service instance group has exactly one member');
            }

            $idle = $this->durationSeconds($this->str($group['idleAfter'] ?? null));

            if ($idle !== null && ($idle < Limits::HIBERNATION_IDLE_MIN_SECONDS || $idle > Limits::HIBERNATION_IDLE_MAX_SECONDS)) {
                $this->add("{$p}.idleAfter", 'must be between '.Limits::HIBERNATION_IDLE_MIN_SECONDS.'s and '.Limits::HIBERNATION_IDLE_MAX_SECONDS.'s');
            }

            foreach ($members as $j => $member) {
                $k = $environment.'|'.$this->str($member['service'] ?? null);

                if (isset($groupOf[$k])) {
                    $this->add("{$p}.members[{$j}].service", "is already a member of group {$groupOf[$k]}");
                }

                $groupOf[$k] = $key;
            }

            $this->unique('hibernation.groups.key', $i, $key, $keys);
        }

        /** @var array<string, string> $byWorkload */
        $byWorkload = [];

        foreach ($workloads as $i => $workload) {
            $key = $groupOf[$this->str($workload['environment'] ?? null).'|'.$this->str($workload['service'] ?? null)] ?? null;

            if ($key === null) {
                continue;
            }

            $byWorkload[$this->str($workload['id'] ?? null)] = $key;

            if (isset($workload['publishOnMesh'])) {
                $this->add("workloads[{$i}].publishOnMesh", "is not allowed on a member of hibernation group {$key}");
            }
        }

        foreach ($routes as $i => $route) {
            $key = null;
            $members = 0;
            $others = 0;

            foreach ($this->list($route['upstreams'] ?? []) as $upstream) {
                $workload = $this->str($upstream['workload'] ?? null);
                $k = $workload !== '' ? ($byWorkload[$workload] ?? null) : null;

                if ($k !== null && ($key === null || $key === $k)) {
                    $key = $k;
                    $members++;
                } else {
                    $others++;
                }
            }

            if ($members > 0 && $others > 0) {
                $this->add("routes[{$i}].upstreams", "mixes members of hibernation group {$key} with other upstreams");
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $w
     * @param  array<string, true>  $netIds
     * @param  array<string, true>  $volIds
     * @param  array<string, string>  $volumeOwners  volume id => "service|environment"
     * @param  array<string, string>  $volServices  shared volumes: volume id => the service it belongs to
     */
    private function workload(int $i, array $w, array $netIds, array $volIds, array &$volumeOwners, array $volServices = []): void
    {
        $p = "workloads[{$i}]";
        $hasPort = isset($w['port']);

        if (isset($w['health']) && ! $hasPort) {
            $this->add("{$p}.health", 'requires port');
        }

        if (isset($w['publishOnMesh']) && ! $hasPort) {
            $this->add("{$p}.publishOnMesh", 'requires port');
        }

        if (is_array($w['publishOnMesh'] ?? null) && isset($w['publishOnMesh']['extra'])) {
            $extra = $this->list($w['publishOnMesh']['extra']);
            $targets = array_map(fn (array $x): string => $this->str($x['target'] ?? null), $extra);

            if (count($extra) > DeploySettings::MAX_PRIVATE_PORTS || count(array_unique($targets)) !== count($targets) || in_array($this->str($w['port'] ?? null), $targets, true)) {
                $this->add("{$p}.publishOnMesh.extra", 'needs at most '.DeploySettings::MAX_PRIVATE_PORTS.' distinct targets other than the workload port');
            }
        }

        if (is_array($w['health'] ?? null)) {
            $this->health("{$p}.health", $w['health']);
        }

        $attached = [];

        foreach ($this->list($w['networks'] ?? []) as $j => $attachment) {
            $network = $this->str($attachment['network'] ?? null);

            if (! isset($netIds[$network])) {
                $this->add("{$p}.networks[{$j}].network", "references unknown network {$network}");
            }

            $this->unique("{$p}.networks.network", $j, $network, $attached);
        }

        $targets = [];
        foreach ($this->list($w['mounts'] ?? []) as $j => $mount) {
            $volume = $this->str($mount['volume'] ?? null);
            $target = $this->str($mount['target'] ?? null);
            // A shared volume belongs to its declared service; workloads of
            // other services of one environment may mount it (D73).
            $owner = ($volServices[$volume] ?? $this->str($w['service'] ?? null)).'|'.$this->str($w['environment'] ?? null);

            if (! isset($volIds[$volume])) {
                $this->add("{$p}.mounts[{$j}].volume", "references unknown volume {$volume}");
            }

            if (isset($volumeOwners[$volume]) && $volumeOwners[$volume] !== $owner) {
                // launchroomd refuses it (policy floor): one volume, one service (or one declared owner) in one environment.
                $this->add("{$p}.mounts[{$j}].volume", "volume {$volume} is mounted by workloads of different services or environments");
            }

            $volumeOwners[$volume] ??= $owner;
            $this->unique("{$p}.mounts.target", $j, $target, $targets);

            if (isset($mount['initOwner']) && ($mount['readOnly'] ?? false) === true) {
                $this->add("{$p}.mounts[{$j}].initOwner", 'is not allowed on a read-only mount');
            }

            if (in_array('.', explode('/', $target), true) || in_array('..', explode('/', $target), true)) {
                $this->add("{$p}.mounts[{$j}].target", "container path {$target} must be clean (no . or .. segments)");
            }

            foreach (Grammar::FORBIDDEN_MOUNT_TARGETS as $forbidden) {
                if ($target === $forbidden || str_starts_with($target, $forbidden.'/')) {
                    $this->add("{$p}.mounts[{$j}].target", "container path {$target} is not allowed (inside {$forbidden})");
                }
            }
        }

        $role = $w['role'] ?? null;

        if ($role === 'draining' && ! isset($w['drainUntil'])) {
            $this->add("{$p}.drainUntil", 'is required when role is draining');
        }

        if ($role !== 'draining' && isset($w['drainUntil'])) {
            $this->add("{$p}.drainUntil", 'is only allowed when role is draining');
        }

        // Scheduled workloads (cron services): launchroomd's cron grammar and
        // zone, never restarted, nothing listening.
        if (is_array($w['schedule'] ?? null)) {
            $cron = is_string($w['schedule']['cron'] ?? null) ? $w['schedule']['cron'] : '';
            $zone = is_string($w['schedule']['timeZone'] ?? null) ? $w['schedule']['timeZone'] : '';

            if (($problem = CronGrammar::error($cron)) !== null) {
                $this->add("{$p}.schedule.cron", $problem);
            }

            if (CronGrammar::timeZoneError($zone) !== null) {
                $this->add("{$p}.schedule.timeZone", "unknown time zone \"{$zone}\"");
            }

            $timeout = $w['schedule']['timeoutSeconds'] ?? null;

            if ($timeout !== null && (! is_int($timeout) || $timeout < ScheduleSettings::MIN_TIMEOUT_SECONDS || $timeout > ScheduleSettings::MAX_TIMEOUT_SECONDS)) {
                $this->add("{$p}.schedule.timeoutSeconds", 'must be between '.ScheduleSettings::MIN_TIMEOUT_SECONDS.' and '.ScheduleSettings::MAX_TIMEOUT_SECONDS);
            }

            if (($w['restart'] ?? null) !== 'no') {
                $this->add("{$p}.schedule", 'requires restart "no"');
            } elseif (isset($w['port']) || isset($w['health']) || isset($w['publishOnMesh'])) {
                $this->add("{$p}.schedule", 'is only allowed without port, health and publishOnMesh');
            }
        }

        $this->runtimeOptions($w, $p);

        // Point-in-time recovery: the WAL archive directory lies in a writable mount (docs/14 §10.2).
        if (is_array($w['walArchive'] ?? null)) {
            $directory = is_string($w['walArchive']['directory'] ?? null) ? $w['walArchive']['directory'] : '';
            $inMount = false;

            foreach ($this->list($w['mounts'] ?? []) as $mount) {
                $target = is_string($mount['target'] ?? null) ? $mount['target'] : null;

                if ($target !== null && ($mount['readOnly'] ?? false) !== true && ($directory === $target || str_starts_with($directory, $target.'/'))) {
                    $inMount = true;
                }
            }

            if (! $inMount) {
                $this->add("{$p}.walArchive.directory", "must be inside one of the workload's writable mounts");
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $health
     */
    private function health(string $p, array $health): void
    {
        $type = $health['type'] ?? null;

        if ($type === 'http' && ! isset($health['path'])) {
            $this->add("{$p}.path", 'is required for http probes');
        }

        if ($type === 'tcp' && (isset($health['path']) || isset($health['expectStatus']) || isset($health['host']))) {
            $this->add($p, 'path, expectStatus and host are only valid for http probes');
        }

        if (isset($health['restartAfter'])) {
            $restartAfter = $this->durationSeconds($this->str($health['restartAfter']));

            if ($restartAfter !== null && ($restartAfter < Limits::RESTART_AFTER_MIN_SECONDS || $restartAfter > Limits::RESTART_AFTER_MAX_SECONDS)) {
                $this->add("{$p}.restartAfter", 'must be between 1m and 1h');
            }
        }

        $seconds = [];

        foreach (['startPeriod', 'interval', 'timeout'] as $name) {
            $seconds[$name] = $this->durationSeconds($this->str($health[$name] ?? null));

            if ($seconds[$name] !== null && $seconds[$name] > Limits::HEALTH_DURATION_SECONDS) {
                $this->add("{$p}.{$name}", 'must be at most 1h');
            }
        }

        if (($seconds['timeout'] ?? 0) > 0 && ($seconds['interval'] ?? 0) > 0 && $seconds['timeout'] > $seconds['interval']) {
            $this->add("{$p}.timeout", 'must not exceed interval');
        }
    }

    /**
     * @param  array<array-key, mixed>  $route
     * @param  array<string, true>  $workloads
     */
    private function route(int $i, array $route, array $workloads): void
    {
        $p = "routes[{$i}]";
        $hosts = $this->strings($route['hosts'] ?? []);
        $redirect = $route['redirectWwwTo'] ?? null;

        if (is_string($redirect) && ! in_array($redirect, $hosts, true)) {
            $this->add("{$p}.redirectWwwTo", "must be one of the route's hosts");
        }

        $upstreams = [];
        $count = count($this->list($route['upstreams'] ?? []));
        $redirectTo = is_array($route['redirect'] ?? null) ? $route['redirect'] : null;
        $stopped = ($route['stopped'] ?? false) === true;
        $maintenance = ($route['maintenance'] ?? false) === true;
        $static = is_array($route['static'] ?? null);

        // A stopped route (D68), a route in maintenance (D145), a redirect route (D126) and a static route (D149) answer by themselves and have no upstreams.
        if ($stopped || $maintenance || $redirectTo !== null || $static ? $count !== 0 : $count === 0) {
            $this->add("{$p}.upstreams", match (true) {
                $stopped => 'a stopped route has no upstreams',
                $maintenance => 'a route in maintenance has no upstreams',
                $redirectTo !== null => 'a redirect route has no upstreams',
                $static => 'a static route has no upstreams',
                default => 'must have at least 1 item',
            });
        }

        if ($maintenance && ($stopped || $redirectTo !== null || $this->list($route['paths'] ?? []) !== [])) {
            $this->add("{$p}.maintenance", 'is never sent with stopped, redirect or paths');
        }

        $this->routeRules($p, $route, $redirectTo, $stopped);

        foreach ($this->list($route['upstreams'] ?? []) as $j => $upstream) {
            $workload = $upstream['workload'] ?? null;
            $address = $upstream['address'] ?? null;

            if (is_string($workload) && is_string($address)) {
                $this->add("{$p}.upstreams[{$j}]", 'use either workload+port or address, not both');
            } elseif (is_string($workload) && ! isset($workloads[$workload])) {
                $this->add("{$p}.upstreams[{$j}].workload", "references unknown workload {$workload}");
            }

            // The request trace's server (docs/23 §5): workload upstreams run on this server.
            if (is_string($workload) && array_key_exists('server', $upstream)) {
                $this->add("{$p}.upstreams[{$j}].server", 'is only allowed with address');
            }

            $this->unique("{$p}.upstreams", $j, $this->str($workload).'|'.$this->str($upstream['port'] ?? null).'|'.$this->str($address), $upstreams);
        }

        $this->responseHeaders($p, $route['headers'] ?? null);

        $protection = $route['protection'] ?? null;

        if (is_array($protection) && is_array($protection['forwardAuth'] ?? null)) {
            $strip = [];

            foreach ($this->strings($protection['forwardAuth']['stripHeaders'] ?? []) as $j => $header) {
                $this->unique("{$p}.protection.forwardAuth.stripHeaders", $j, $header, $strip);
            }
        }

        // Web firewall (docs/03 §13.3): exclusions only for detection rules, unique; never with client certificates.
        $waf = $route['waf'] ?? null;

        if (is_array($waf)) {
            $exclusions = [];

            foreach ($this->list($waf['exclusions'] ?? []) as $j => $exclusion) {
                $rule = $exclusion['rule'] ?? null;

                if (! is_int($rule) || $rule < Limits::WAF_EXCLUDABLE_MIN || $rule > Limits::WAF_EXCLUDABLE_MAX) {
                    $this->add("{$p}.waf.exclusions[{$j}].rule", 'only detection rules '.Limits::WAF_EXCLUDABLE_MIN.'–'.Limits::WAF_EXCLUDABLE_MAX.' can be excluded');
                }

                $this->unique("{$p}.waf.exclusions", $j, $this->str($rule).'|'.$this->str($exclusion['path'] ?? null).'|'.$this->str($exclusion['target'] ?? null), $exclusions);
            }

            $bodies = [];

            foreach ($this->list($waf['uninspectedBodies'] ?? []) as $j => $body) {
                $this->unique("{$p}.waf.uninspectedBodies", $j, $this->str($body), $bodies);
            }

            if (isset($route['clientAuth'])) {
                $this->add("{$p}.waf", 'is never sent with clientAuth');
            }
        }

        // Client certificates (mTLS, docs/03 §4.3): every trusted certificate must be a CA.
        $clientAuth = $route['clientAuth'] ?? null;

        if (is_array($clientAuth)) {
            $cas = [];

            foreach ($this->strings($clientAuth['caCertificates'] ?? []) as $j => $ca) {
                $this->unique("{$p}.clientAuth.caCertificates", $j, $ca, $cas);
                $der = base64_decode($ca, true);
                $parsed = $der === false ? false : openssl_x509_parse("-----BEGIN CERTIFICATE-----\n".chunk_split($ca, 64, "\n")."-----END CERTIFICATE-----\n");
                $constraints = is_array($parsed) && is_array($parsed['extensions'] ?? null) ? ($parsed['extensions']['basicConstraints'] ?? '') : null;

                if ($constraints === null) {
                    $this->add("{$p}.clientAuth.caCertificates[{$j}]", 'is not an X.509 certificate');
                } elseif (! is_string($constraints) || ! str_contains($constraints, 'CA:TRUE')) {
                    $this->add("{$p}.clientAuth.caCertificates[{$j}]", 'is not a CA certificate');
                }
            }
        }
    }

    /**
     * Typed routing (D126-D128, the rules of `state.RouteSpec.validate`
     * the schema can't express): redirect targets, path prefixes without
     * dot segments and unique, allow-list ranges, protection exceptions.
     *
     * @param  array<array-key, mixed>  $route
     * @param  array<array-key, mixed>|null  $redirect
     */
    private function routeRules(string $p, array $route, ?array $redirect, bool $stopped): void
    {
        if ($redirect !== null) {
            $url = $this->str($redirect['url'] ?? null);
            $keepPath = ($redirect['keepPath'] ?? false) === true;

            if (RouteRules::redirectUrl($url, $keepPath) !== $url) {
                $this->add("{$p}.redirect.url", 'is not a valid redirect target');
            }

            foreach (['paths', 'protection', 'clientAuth', 'waf'] as $field) {
                if (isset($route[$field])) {
                    $this->add("{$p}.{$field}", 'is never sent with redirect');
                }
            }

            if ($stopped) {
                $this->add("{$p}.stopped", 'is never sent with redirect');
            }
        }

        $prefixes = [];

        foreach ($this->list($route['paths'] ?? []) as $j => $path) {
            $prefix = $this->str($path['prefix'] ?? null);

            if (RouteRules::pathPrefix($prefix) !== $prefix) {
                $this->add("{$p}.paths[{$j}].prefix", 'is not a valid path prefix');
            }

            $this->unique("{$p}.paths.prefix", $j, strtolower($prefix), $prefixes);
        }

        foreach ($this->strings($route['allowFrom'] ?? []) as $j => $range) {
            if (RouteRules::allowedRange($range) !== $range) {
                $this->add("{$p}.allowFrom[{$j}]", 'is not an allowed range');
            }
        }

        $protection = is_array($route['protection'] ?? null) ? $route['protection'] : [];

        foreach ($this->strings($protection['except'] ?? []) as $j => $exception) {
            if (RouteRules::pathPrefix($exception) !== $exception) {
                $this->add("{$p}.protection.except[{$j}]", 'is not a valid path prefix');
            }
        }

        // Rate limit (D147): only on routes that proxy to an app.
        $rateLimit = is_array($route['rateLimit'] ?? null) ? $route['rateLimit'] : null;

        if ($rateLimit !== null) {
            foreach (['redirect' => $redirect !== null, 'stopped' => $stopped, 'maintenance' => ($route['maintenance'] ?? false) === true, 'clientAuth' => isset($route['clientAuth'])] as $field => $set) {
                if ($set) {
                    $this->add("{$p}.rateLimit", "is never sent with {$field}");
                }
            }

            $rules = [];

            foreach ($this->list($rateLimit['rules'] ?? []) as $j => $rule) {
                $prefix = $rule['prefix'] ?? null;

                if ($prefix !== null && RouteRules::pathPrefix($this->str($prefix)) !== $prefix) {
                    $this->add("{$p}.rateLimit.rules[{$j}].prefix", 'is not a valid path prefix');
                }

                $this->unique("{$p}.rateLimit.rules", $j, $this->str($prefix).'|'.$this->str($rule['requests'] ?? null).'|'.$this->str($rule['windowSeconds'] ?? null), $rules);
            }

            foreach ($this->strings($rateLimit['except'] ?? []) as $j => $exception) {
                if (RouteRules::pathPrefix($exception) !== $exception) {
                    $this->add("{$p}.rateLimit.except[{$j}]", 'is not a valid path prefix');
                }
            }
        }

        // Bot protection (D158): only on routes that serve the app to anyone.
        $botCheck = is_array($route['botCheck'] ?? null) ? $route['botCheck'] : null;

        if ($botCheck !== null) {
            foreach (['redirect' => $redirect !== null, 'stopped' => $stopped, 'maintenance' => ($route['maintenance'] ?? false) === true, 'clientAuth' => isset($route['clientAuth']), 'protection' => isset($route['protection'])] as $field => $set) {
                if ($set) {
                    $this->add("{$p}.botCheck", "is never sent with {$field}");
                }
            }

            $except = [];

            foreach ($this->strings($botCheck['except'] ?? []) as $j => $exception) {
                if (RouteRules::pathPrefix($exception) !== $exception) {
                    $this->add("{$p}.botCheck.except[{$j}]", 'is not a valid path prefix');
                }

                $this->unique("{$p}.botCheck.except", $j, $exception, $except);
            }
        }
    }

    /**
     * A route's and its paths' static serving (D149, Go
     * RouteSpec.validateStatic): a known site, never on a stopped,
     * maintenance, redirect or client-certificate route, and a static path
     * has no upstreams.
     *
     * @param  array<array-key, mixed>  $route
     * @param  array<string, true>  $sites
     */
    private function routeStatic(string $p, array $route, array $sites): void
    {
        $static = is_array($route['static'] ?? null) ? $route['static'] : null;

        if ($static !== null) {
            $site = $this->str($static['site'] ?? null);

            if (! isset($sites[$site])) {
                $this->add("{$p}.static.site", "references unknown static site {$site}");
            }

            $this->staticFallback("{$p}.static", $static, $sites);

            $conflict = match (true) {
                ($route['stopped'] ?? false) === true => 'a stopped route serves no files',
                ($route['maintenance'] ?? false) === true => 'a route in maintenance serves no files',
                isset($route['redirect']) => 'a redirect route serves no files',
                isset($route['clientAuth']) => 'a route with client certificates serves no files',
                default => null,
            };

            if ($conflict !== null) {
                $this->add("{$p}.static", $conflict);
            }
        }

        foreach ($this->list($route['paths'] ?? []) as $j => $path) {
            $pathStatic = is_array($path['static'] ?? null) ? $path['static'] : null;

            if ($pathStatic === null) {
                continue;
            }

            $site = $this->str($pathStatic['site'] ?? null);

            if (! isset($sites[$site])) {
                $this->add("{$p}.paths[{$j}].static.site", "references unknown static site {$site}");
            }

            $this->staticFallback("{$p}.paths[{$j}].static", $pathStatic, $sites);

            if ($this->list($path['upstreams'] ?? []) !== []) {
                $this->add("{$p}.paths[{$j}].upstreams", 'a static path has no upstreams');
            }
        }
    }

    /**
     * RouteSpec.assets (D171, Go RouteSpec.validateAssets): known sites,
     * each once, only on a route that proxies to an app.
     *
     * @param  array<array-key, mixed>  $route
     * @param  array<string, true>  $sites
     */
    private function routeAssets(string $p, array $route, array $sites): void
    {
        $assets = is_array($route['assets'] ?? null) ? $route['assets'] : null;

        if ($assets === null) {
            return;
        }

        if (($route['stopped'] ?? false) === true || ($route['maintenance'] ?? false) === true || isset($route['redirect']) || isset($route['static']) || isset($route['clientAuth'])) {
            $this->add("{$p}.assets", 'only a route that proxies to an app has assets');
        }

        $seen = [];

        foreach ($this->list($assets['versions'] ?? []) as $i => $version) {
            $site = $this->str($version['site'] ?? null);

            if (! isset($sites[$site])) {
                $this->add("{$p}.assets.versions[{$i}].site", "references unknown static site {$site}");
            }

            $this->unique("{$p}.assets.versions", $i, $site, $seen);
        }

        $this->responseHeaders("{$p}.assets", $assets['headers'] ?? null);
    }

    /** Response headers the edge sets (Go validateResponseHeaders). */
    private function responseHeaders(string $p, mixed $headers): void
    {
        foreach (is_array($headers) ? $headers : [] as $name => $value) {
            if (is_string($value) && (str_contains($value, '{') || str_contains($value, '}'))) {
                $this->add("{$p}.headers[\"{$name}\"]", 'must not contain { or }');
            }

            if (RouteRules::deniedHeader((string) $name)) {
                $this->add("{$p}.headers[\"{$name}\"]", 'is a header a route may not set');
            }
        }
    }

    /**
     * RouteStatic.fallback (Go RouteStatic.validate): known sites, never
     * the route's own, each once.
     *
     * @param  array<array-key, mixed>  $static
     * @param  array<string, true>  $sites
     */
    private function staticFallback(string $p, array $static, array $sites): void
    {
        $seen = [];

        foreach ($this->strings($static['fallback'] ?? []) as $i => $fallback) {
            if ($fallback === $this->str($static['site'] ?? null)) {
                $this->add("{$p}.fallback[{$i}]", "is the route's own site");
            }

            if (! isset($sites[$fallback])) {
                $this->add("{$p}.fallback[{$i}]", "references unknown static site {$fallback}");
            }

            $this->unique("{$p}.fallback", $i, $fallback, $seen);
        }
    }

    /**
     * Bucket mirrors (D160, Go BucketMirrorSpec.validate): unique per
     * instance, a serving Bucket workload of this state, a copy on another
     * server and a pause of 30 s to 1 h.
     *
     * @param  list<array<string, mixed>>  $mirrors
     * @param  list<array<string, mixed>>  $workloads
     */
    private function bucketMirrors(array $mirrors, array $workloads, string $serverId): void
    {
        $byId = [];

        foreach ($workloads as $workload) {
            $byId[$this->str($workload['id'] ?? null)] = $workload;
        }

        $ids = [];

        foreach ($mirrors as $i => $mirror) {
            $this->at = ['bucketMirrors', $i];
            $p = "bucketMirrors[{$i}]";
            $this->unique('bucketMirrors.id', $i, $this->str($mirror['id'] ?? null), $ids);
            $seconds = $this->durationSeconds($this->str($mirror['interval'] ?? null));

            if ($seconds !== null && ($seconds < Limits::BUCKET_MIRROR_MIN_SECONDS || $seconds > Limits::BUCKET_MIRROR_MAX_SECONDS)) {
                $this->add("{$p}.interval", 'must be between 30s and 1h');
            }

            if ($this->str($mirror['targetServer'] ?? null) === $serverId) {
                $this->add("{$p}.targetServer", 'is this server: a copy lives on another server');
            }

            $id = $this->str($mirror['workload'] ?? null);
            $workload = $byId[$id] ?? null;

            if ($workload === null) {
                $this->add("{$p}.workload", "references unknown workload {$id}");
            } elseif (! is_array($workload['buckets'] ?? null)) {
                $this->add("{$p}.workload", "workload {$id} has no buckets");
            } elseif (($workload['role'] ?? null) !== 'serving') {
                $this->add("{$p}.workload", "workload {$id} isn't serving");
            }
        }

        $this->at = null;
    }

    /**
     * @param  array<string, true>  $seen
     */
    private function unique(string $path, int $index, string $value, array &$seen): void
    {
        if (isset($seen[$value])) {
            $this->add("{$path}[{$index}]", "duplicate value {$value}");
        }

        $seen[$value] = true;
    }

    private function add(string $path, string $message): void
    {
        if (count($this->problems) >= self::MAX_PROBLEMS || isset($this->seen["{$path}: {$message}"])) {
            return;
        }

        $this->seen["{$path}: {$message}"] = true;
        $this->problems[] = new NodeStateProblem($path, $message, $this->at[0] ?? null, $this->at[1] ?? null);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        return array_map(static fn (mixed $item): array => is_array($item) ? $item : [], $value);
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        return array_map($this->str(...), $value);
    }

    private function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private function canonicalSubnet(string $cidr): bool
    {
        if (preg_match('#^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})/(\d{1,2})$#', $cidr, $m) !== 1) {
            return false;
        }

        $bits = (int) $m[5];

        if ($bits < 8 || $bits > 30) {
            return false;
        }

        $octets = array_map(intval(...), array_slice($m, 1, 4));

        foreach ($octets as $octet) {
            if ($octet > 255) {
                return false;
            }
        }

        $address = ($octets[0] << 24) | ($octets[1] << 16) | ($octets[2] << 8) | $octets[3];
        $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;

        return ($address & $mask) === $address;
    }

    private function durationSeconds(string $duration): ?float
    {
        if (preg_match('/^(\d+)(ms|s|m|h)$/', $duration, $m) !== 1) {
            return null;
        }

        return (float) $m[1] * match ($m[2]) {
            'ms' => 0.001,
            's' => 1,
            'm' => 60,
            default => 3600,
        };
    }

    /**
     * "/workloads/2/networks/0/network" → "workloads[2].networks[0].network",
     * with the top-level list entry it belongs to (["workloads", 2]).
     *
     * @return array{string, array{string, int}|null}
     */
    private function pointerToPath(string $pointer): array
    {
        $path = '';
        $parts = array_values(array_filter(explode('/', $pointer), static fn (string $part): bool => $part !== ''));

        foreach ($parts as $part) {
            $path .= ctype_digit($part) ? "[{$part}]" : ($path === '' ? $part : ".{$part}");
        }

        $at = count($parts) >= 2 && ctype_digit($parts[1]) ? [$parts[0], (int) $parts[1]] : null;

        return [$path === '' ? 'document' : $path, $at];
    }

    /**
     * Go `validateRuntimeOptions` (D130): /dev/shm and the tmpfs sizes each
     * within the memory limit, tmpfs targets clean, allowed, unique and off
     * every volume mount.
     *
     * @param  array<array-key, mixed>  $w
     */
    private function runtimeOptions(array $w, string $p): void
    {
        $memory = is_array($w['resources'] ?? null) && is_int($w['resources']['memoryMb'] ?? null) ? $w['resources']['memoryMb'] : 0;
        $shm = $w['shmSizeMb'] ?? 0;

        if (! is_int($shm) || $shm < 0 || $shm > $memory) {
            $this->add("{$p}.shmSizeMb", "must be between 0 and the memory limit ({$memory} MB)");
        }

        $tmpfs = $this->list($w['tmpfs'] ?? []);

        if (count($tmpfs) > Limits::TMPFS_MOUNTS) {
            $this->add("{$p}.tmpfs", 'at most '.Limits::TMPFS_MOUNTS.' entries');
        }

        $total = 0;
        $seen = [];

        foreach ($tmpfs as $i => $entry) {
            $target = is_string($entry['target'] ?? null) ? $entry['target'] : '';
            $size = is_int($entry['sizeMb'] ?? null) ? $entry['sizeMb'] : 0;
            $total += $size;

            if (preg_match(Grammar::CONTAINER_PATH, $target) !== 1 || array_any(explode('/', $target), static fn (string $seg): bool => $seg === '.' || $seg === '..')
                || array_any(Grammar::FORBIDDEN_MOUNT_TARGETS, static fn (string $f): bool => $target === $f || str_starts_with($target, $f.'/'))) {
                $this->add("{$p}.tmpfs[{$i}].target", "invalid container path \"{$target}\"");
            }

            foreach ($this->list($w['mounts'] ?? []) as $mount) {
                $mt = is_string($mount['target'] ?? null) ? $mount['target'] : '';

                if ($mt !== '' && ($target === $mt || str_starts_with($target, $mt.'/') || str_starts_with($mt, $target.'/') || $mt === '/')) {
                    $this->add("{$p}.tmpfs[{$i}].target", "overlaps the volume mount at {$mt}");
                }
            }

            if (isset($seen[$target])) {
                $this->add("{$p}.tmpfs.target", "duplicate \"{$target}\"");
            }

            $seen[$target] = true;
        }

        if ($total > $memory) {
            $this->add("{$p}.tmpfs", "sizes add up to {$total} MB, more than the memory limit ({$memory} MB)");
        }
    }
}
