<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Service kinds (docs/04 §1).
 */
enum ServiceKind: string
{
    /** Built from a git repository. */
    case App = 'app';

    /** A prebuilt image (mirrored, never built). */
    case Image = 'image';

    /** An engine driver (Postgres, MySQL, Redis/Valkey). */
    case Database = 'database';

    /** Same image as its parent app, different command. */
    case Worker = 'worker';

    /** Same image as its parent app, a schedule and a command. */
    case Cron = 'cron';

    /**
     * S3-compatible storage on its own volume, served by a storage engine
     * with the buckets launchroomd creates (D144). Private by default: no
     * generated domain, reached by slug on the environment network.
     */
    case Bucket = 'bucket';

    /**
     * Something that runs elsewhere (D159): an email provider, a database
     * at a provider, any set of keys. It runs nothing on a server; apps
     * reach it through the variables it holds per environment.
     */
    case External = 'external';

    /**
     * Whether deployments of this kind need an image build (or the parent's build).
     */
    public function isBuilt(): bool
    {
        return in_array($this, [self::App, self::Worker, self::Cron], true);
    }

    /**
     * Databases keep data in their engine's volume: never overlapped, never
     * moved automatically (docs/04 §8, docs/02 §6). Other services with a
     * volume stop before they start too, unless they allow two copies
     * (ServiceInstance::stopsBeforeStart), and are pinned to their volume's
     * server (ServiceInstance::isStateful).
     */
    public function isStateful(): bool
    {
        return $this === self::Database;
    }

    public function requiresParent(): bool
    {
        return in_array($this, [self::Worker, self::Cron], true);
    }

    /**
     * Whose image a worker or cron runs: a worker an app's (one build for
     * the web and queue processes), a cron an app's or an image service's
     * (the same pinned image with its own command, D152).
     */
    public function acceptsParent(self $parent): bool
    {
        return match ($this) {
            self::Worker => $parent === self::App,
            self::Cron => in_array($parent, [self::App, self::Image], true),
            default => false,
        };
    }

    /**
     * Whether the kind serves HTTP (domains, routes, a private URL). Apps and
     * images get a generated domain when they have a port; a Bucket service
     * gets a domain only when someone adds one (ServiceProvisioner).
     */
    public function isWeb(): bool
    {
        return in_array($this, [self::App, self::Image, self::Bucket], true);
    }

    /**
     * An engine owns the service's image, command, volume and generated
     * credentials: databases and Bucket services. People change their
     * version, size and (for buckets) the bucket list, never the command.
     * An external service (D159) has no command at all: launchroom owns
     * its shape the same way.
     */
    public function isManaged(): bool
    {
        return in_array($this, [self::Database, self::Bucket, self::External], true);
    }

    /**
     * Has volumes of its own (Settings → Volumes), which it can share with
     * other services (D73). A database's volume belongs to its engine.
     */
    public function ownsVolumes(): bool
    {
        return in_array($this, [self::App, self::Image], true);
    }

    /**
     * May mount another service's volume: it runs code that reads files (D73).
     */
    public function canMountSharedVolume(): bool
    {
        return ! $this->isManaged();
    }

    /**
     * Deploys new versions of its own source; workers and crons follow their
     * app, databases are restarted.
     */
    /** Nothing of it ever runs on a server (D159): no deployment, workload, logs or metrics. */
    public function runsNothing(): bool
    {
        return $this === self::External;
    }

    public function deploysNewVersions(): bool
    {
        return in_array($this, [self::App, self::Image], true);
    }

    /** The source a service of this kind has; null: it runs its parent's image. */
    public function sourceType(): ?ServiceSourceType
    {
        return match ($this) {
            self::App => ServiceSourceType::Git,
            self::Image => ServiceSourceType::Image,
            self::Database => ServiceSourceType::Database,
            self::Bucket => ServiceSourceType::Bucket,
            self::External => ServiceSourceType::External,
            self::Worker, self::Cron => null,
        };
    }

    public function sourceLabel(): string
    {
        return match ($this) {
            self::App => 'git repository',
            self::Image => 'image reference',
            self::Database => 'database engine',
            self::Bucket => 'storage engine',
            self::External => 'preset',
            self::Worker, self::Cron => 'parent app',
        };
    }

    /**
     * What a config file may set for this kind besides kind, name, enabled,
     * scaling and variables (docs/18 §3.2).
     *
     * @return list<string>
     */
    public function configFields(): array
    {
        return match ($this) {
            self::App => ['rootDirectory', 'branch', 'build', 'deploy', 'domains', 'volumes', 'connections'],
            self::Image => ['image', 'deploy', 'domains', 'volumes', 'connections'],
            self::Database => ['engine', 'version'],
            self::Bucket => ['buckets', 'domains'],
            self::External => ['external'],
            self::Worker, self::Cron => ['of', 'branch', 'deploy', 'connections'],
        };
    }

    public function hasConfigField(string $field): bool
    {
        return in_array($field, $this->configFields(), true);
    }

    public function label(): string
    {
        return $this === self::External ? 'External service' : ucfirst($this->value);
    }
}
