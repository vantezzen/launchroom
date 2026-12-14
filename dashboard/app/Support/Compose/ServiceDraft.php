<?php

declare(strict_types=1);

namespace App\Support\Compose;

use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintConnection;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintFirewallException;
use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintScaling;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Services\ConfigFile;
use App\Data\Services\HealthcheckSettings;
use App\Data\Services\ScheduleSettings;
use App\Data\Services\TmpfsMount;
use App\Enums\Backups\VolumeConsistency;
use App\Enums\BlueprintNoteKind;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\ServiceKind;

/**
 * One Compose service while ComposeTranslator works on it (mutable, internal).
 */
final class ServiceDraft
{
    public ServiceKind $kind = ServiceKind::Image;

    public ?string $logo = null;

    public ?string $image = null;

    public ?BlueprintBuild $build = null;

    public ?BlueprintDatabase $database = null;

    /** A well-known database image (managed or kept as a container). */
    public ?DatabaseEngine $databaseImage = null;

    /** Becomes a managed database (rather than a plain container). */
    public bool $managed = false;

    public ?string $parent = null;

    /** A template process with `x-launchroom.schedule` is a cron (D152). */
    public ?ScheduleSettings $schedule = null;

    public ?int $port = null;

    public bool $public = false;

    public ?bool $publicOverride = null;

    public ?string $domain = null;

    /** @var list<string>|null */
    public ?array $entrypoint = null;

    /** @var list<string>|null */
    public ?array $command = null;

    public ?HealthcheckSettings $healthcheck = null;

    public BlueprintScaling $scaling;

    /** @var list<string> */
    public array $capabilities = [];

    /** Compose `stop_grace_period` in seconds (1 to 300). */
    public ?int $stopTimeoutSeconds = null;

    /** Compose `stop_signal` when it isn't SIGTERM (SIGINT). */
    public ?string $stopSignal = null;

    /** Compose `shm_size` in MB (D130). */
    public ?int $shmSizeMb = null;

    /** @var list<TmpfsMount> Compose `tmpfs` and `type: tmpfs` volumes (D130) */
    public array $tmpfs = [];

    /** Compose `user`, a name or uid[:gid] (D130). */
    public ?string $user = null;

    /** @var list<string> */
    public array $volumes = [];

    public int $bindMounts = 0;

    /** @var array<string, array{raw: string, value: string, resolved: string, secret: bool, line: int|null}> */
    public array $env = [];

    /** @var array<string, string> raw environment of the source (databases: credentials) */
    public array $rawEnv = [];

    /** @var array<string, string> resolved environment of the source */
    public array $resolvedEnv = [];

    /** @var list<string> Compose service names from depends_on */
    public array $dependsOn = [];

    /** @var array<string, ConnectionStyle> blueprint key => style */
    public array $connections = [];

    /** @var array<string, ConnectionStyle> template overrides: blueprint key => style */
    public array $connectStyles = [];

    /** @var list<string> host names other services may use for it */
    public array $aliases = [];

    /** @var list<BlueprintNote> */
    public array $notes = [];

    /** @var list<string>|null raw command words (redis `--requirepass`) */
    public ?array $rawCommand = null;

    /** @var list<ConfigFile> Compose `configs` with inline content (D65) */
    public array $files = [];

    /** @var array<string, string> templates' `x-launchroom.provides`: what a connection to it injects (D65) */
    public array $provides = [];

    /** @var list<int> more ports other services reach (Compose `expose` and further `ports`, D137) */
    public array $privatePorts = [];

    /** @var list<BlueprintFirewallException> templates' `x-launchroom.firewall.exceptions` (D137) */
    public array $firewallExceptions = [];

    /** Templates' `x-launchroom.backup`: how backups read its volumes (`pause` for databases kept as images). */
    public ?VolumeConsistency $backupConsistency = null;

    /**
     * @param  array<array-key, mixed>  $definition
     */
    public function __construct(
        public readonly string $composeName,
        public string $key,
        public string $name,
        public readonly array $definition,
    ) {
        $this->scaling = new BlueprintScaling;
    }

    /** Returns null so it can stand in a `match` arm. */
    public function note(BlueprintNoteKind $kind, string $message, string $field, ?int $line): null
    {
        $this->notes[] = new BlueprintNote($kind, $message, $field, $line);

        return null;
    }

    public function toBlueprint(): BlueprintService
    {
        $notes = $this->notes;
        usort($notes, static fn (BlueprintNote $a, BlueprintNote $b): int => [self::rank($a->kind), $a->line ?? PHP_INT_MAX] <=> [self::rank($b->kind), $b->line ?? PHP_INT_MAX]);

        return new BlueprintService(
            key: $this->key,
            name: $this->name,
            kind: $this->kind,
            logo: $this->logo,
            image: $this->kind === ServiceKind::Image ? $this->image : null,
            build: $this->kind === ServiceKind::App ? $this->build : null,
            database: $this->kind === ServiceKind::Database ? $this->database : null,
            parent: $this->kind->requiresParent() ? $this->parent : null,
            port: $this->kind->isWeb() ? $this->port : null,
            public: $this->kind->isWeb() && ($this->publicOverride ?? $this->public),
            domain: $this->domain,
            entrypoint: $this->kind === ServiceKind::Database ? null : $this->entrypoint,
            startCommand: $this->kind === ServiceKind::Database ? null : $this->command,
            healthcheck: $this->kind->isWeb() ? $this->healthcheck : null,
            scaling: $this->blueprintScaling(),
            capabilities: $this->kind === ServiceKind::Database ? [] : $this->capabilities,
            volumes: $this->kind->ownsVolumes() ? $this->volumes : [],
            variables: $this->kind === ServiceKind::Database ? [] : array_map(
                static fn (string $key, array $entry): BlueprintVariable => new BlueprintVariable($key, $entry['value'], $entry['secret']),
                array_keys($this->env),
                $this->env,
            ),
            connections: array_map(
                static fn (string $to, ConnectionStyle $style): BlueprintConnection => new BlueprintConnection($to, $style),
                array_keys($this->connections),
                $this->connections,
            ),
            notes: $notes,
            files: in_array($this->kind, [ServiceKind::App, ServiceKind::Image, ServiceKind::Worker], true) ? $this->files : [],
            provides: $this->kind->isWeb() ? array_map(
                static fn (string $key, string $value): BlueprintVariable => new BlueprintVariable($key, $value),
                array_keys($this->provides),
                $this->provides,
            ) : [],
            backupConsistency: $this->kind->ownsVolumes() && $this->volumes !== [] ? $this->backupConsistency : null,
            stopTimeoutSeconds: $this->kind === ServiceKind::Database ? null : $this->stopTimeoutSeconds,
            stopSignal: $this->kind === ServiceKind::Database ? null : $this->stopSignal,
            shmSizeMb: $this->kind === ServiceKind::Database ? null : $this->shmSizeMb,
            tmpfs: $this->kind === ServiceKind::Database ? [] : $this->tmpfs,
            user: $this->kind === ServiceKind::Database ? null : $this->user,
            schedule: $this->kind === ServiceKind::Cron ? $this->schedule : null,
            privatePorts: $this->kind->isWeb() ? array_values(array_diff($this->privatePorts, [$this->port])) : [],
            firewallExceptions: $this->kind->isWeb() ? $this->firewallExceptions : [],
        );
    }

    /**
     * A managed database keeps its single replica but takes a CPU and
     * memory limit (D137); other services keep what the file said.
     */
    private function blueprintScaling(): ?BlueprintScaling
    {
        $scaling = $this->kind === ServiceKind::Database
            ? new BlueprintScaling(cpus: $this->scaling->cpus, memoryMb: $this->scaling->memoryMb)
            : $this->scaling;

        return $scaling->isEmpty() ? null : $scaling;
    }

    private static function rank(BlueprintNoteKind $kind): int
    {
        return match ($kind) {
            BlueprintNoteKind::Refused => 0,
            BlueprintNoteKind::Warning => 1,
            BlueprintNoteKind::Translated => 2,
            BlueprintNoteKind::Ignored => 3,
        };
    }
}
