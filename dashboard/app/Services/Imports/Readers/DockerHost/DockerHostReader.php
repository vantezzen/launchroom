<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\DockerHost;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Data\Protocol\V1\HostInspectionResult;
use App\Data\Protocol\V1\Tasks\HostInspectionSpec;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Tasks\DaemonTasks;
use App\Support\Crypto\PublicKeyFormat;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use App\Support\InstallCommands;
use Carbon\CarbonImmutable;
use JsonException;
use SensitiveParameter;

/**
 * Reads one of the team's own servers as a plain Docker host (D143,
 * docs/25 §2.6, docs/09 R53): the containers, volumes and networks another
 * platform or plain `docker compose` runs there, through the
 * `host_inspection` task. Only while the server's own `.env` allows it
 * (`./launchroom host-inspection on`): launchroomd announces the
 * `hostInspection` feature and its expiry only then, and dockerd-guard
 * refuses the reads otherwise.
 *
 * The source's sealed "token" is the server's public id (there is no
 * account to sign in to); the server is looked up in the importing team
 * on every read. Discovery runs in two steps on the paused-discovery path:
 * the first call makes a key pair for the task (its private half sealed
 * into the run's vault), creates the task and pauses; later calls look at
 * the task until it finished, then open its sealed values with that key.
 */
final readonly class DockerHostReader implements SourceReader
{
    /** How long the task may take on the server (design §2.5). */
    public const int TASK_TIMEOUT_SECONDS = 300;

    /** How often a paused discovery looks at the task again. */
    private const int POLL_SECONDS = 5;

    /** How long a discovery waits for a server that doesn't pick the task up. */
    private const int GIVE_UP_SECONDS = 600;

    public function __construct(private DaemonTasks $tasks) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::DockerHost;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $server = $this->server($connection);
        self::assertAllowed($server);

        return new SourceAccount(name: $server->name, scopes: ['read containers, volumes and networks']);
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $server = $this->server($connection);
        $state = $checkpoint instanceof DiscoveryCheckpoint ? $checkpoint->state : [];
        $taskId = is_string($state['task'] ?? null) ? $state['task'] : null;
        $keyRef = is_string($state['key'] ?? null) ? $state['key'] : null;
        $since = is_string($state['since'] ?? null) ? CarbonImmutable::parse($state['since']) : CarbonImmutable::now();

        if ($taskId === null || ! $values->has($keyRef)) {
            return $this->start($server, $values, $progress);
        }

        $task = DaemonTask::query()->where('team_id', $server->team_id)->where('server_id', $server->id)->where('public_id', $taskId)->first();

        if (! $task instanceof DaemonTask) {
            return $this->start($server, $values, $progress);
        }

        if ($task->status === DaemonTaskStatus::Succeeded && $task->result?->hostInspection instanceof HostInspectionResult) {
            $progress->report(DiscoveryPhase::Services, 0);

            return DiscoveryResult::complete(new DockerHostInventory($task->result->hostInspection, $this->open($task->result->hostInspection->sealed, (string) $values->reveal($keyRef)), $values, $progress)->build($server->name, $server->public_id));
        }

        if ($task->status->isTerminal()) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, $this->failure($server, $task));
        }

        if ($since->addSeconds(self::GIVE_UP_SECONDS)->isPast()) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, "{$server->name} didn’t read its containers in time. Check that it is online, then try again.");
        }

        $progress->report(DiscoveryPhase::Projects, 0);

        return DiscoveryResult::paused(new DiscoveryCheckpoint($state), CarbonImmutable::now()->addSeconds(self::POLL_SECONDS));
    }

    /**
     * Whether the server's own switch allows reading it now, and until when.
     */
    public static function allowedUntil(Server $server): ?CarbonImmutable
    {
        $until = $server->runtime?->hostInspectionUntil;

        if (! $server->supportsDaemonFeature(DaemonFeature::HostInspection) || $until === null) {
            return null;
        }

        $until = CarbonImmutable::parse($until);

        return $until->isFuture() ? $until : null;
    }

    /**
     * @throws SourceReaderFailed
     */
    public static function assertAllowed(Server $server): void
    {
        if (! self::allowedUntil($server) instanceof CarbonImmutable) {
            throw new SourceReaderFailed(SourceFailureReason::ApiDisabled, "Reading {$server->name} isn’t allowed on the server itself. Run ".self::command($server).' there, then try again.');
        }
    }

    /** The command that allows it on the server, for 7 days. */
    public static function command(Server $server): string
    {
        return InstallCommands::hostInspection($server->is_control_plane, rtrim(config()->string('app.url'), '/'));
    }

    private function start(Server $server, SealedValues $values, DiscoveryProgress $progress): DiscoveryResult
    {
        self::assertAllowed($server);
        $keypair = sodium_crypto_box_keypair();
        $keyRef = $values->seal(base64_encode($keypair));
        $task = $this->tasks->create(
            teamId: $server->team_id,
            spec: new HostInspectionSpec(PublicKeyFormat::formatX25519(sodium_crypto_box_publickey($keypair))),
            timeoutSeconds: self::TASK_TIMEOUT_SECONDS,
            pin: $server,
        );
        sodium_memzero($keypair);
        $progress->report(DiscoveryPhase::Projects, 0);

        return DiscoveryResult::paused(
            new DiscoveryCheckpoint(['task' => $task->public_id, 'key' => $keyRef, 'since' => CarbonImmutable::now()->toIso8601String()]),
            CarbonImmutable::now()->addSeconds(self::POLL_SECONDS),
        );
    }

    /**
     * Opens the result's sealed values with the task's private key.
     *
     * @return array<string, array{env?: array<string, string>, labels?: array<string, string>, cmd?: list<string>, entrypoint?: list<string>}>
     *
     * @throws SourceReaderFailed
     */
    private function open(string $sealed, #[SensitiveParameter] string $keypair): array
    {
        $box = base64_decode($sealed, true);
        $pair = base64_decode($keypair, true);
        $plain = $box === false || $pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES ? false : sodium_crypto_box_seal_open($box, $pair);

        if ($pair !== false) {
            sodium_memzero($pair);
        }

        if ($plain === false) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The server’s answer couldn’t be opened with this import’s key. Try again.');
        }

        try {
            $decoded = json_decode($plain, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        } finally {
            sodium_memzero($plain);
        }

        return is_array($decoded) ? $this->shape($decoded) : [];
    }

    /**
     * Keeps only the shape the protocol defines (HostInspectionValues).
     *
     * @param  array<array-key, mixed>  $decoded
     * @return array<string, array{env?: array<string, string>, labels?: array<string, string>, cmd?: list<string>, entrypoint?: list<string>}>
     */
    private function shape(array $decoded): array
    {
        $map = static function (mixed $value): array {
            $out = [];

            foreach (is_array($value) ? $value : [] as $key => $item) {
                if (is_string($key) && is_string($item)) {
                    $out[$key] = $item;
                }
            }

            return $out;
        };
        $list = static fn (mixed $value): array => is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
        $out = [];

        foreach ($decoded as $id => $container) {
            if (is_string($id) && is_array($container)) {
                $out[$id] = ['env' => $map($container['env'] ?? null), 'labels' => $map($container['labels'] ?? null), 'cmd' => $list($container['cmd'] ?? null), 'entrypoint' => $list($container['entrypoint'] ?? null)];
            }
        }

        return $out;
    }

    private function failure(Server $server, DaemonTask $task): string
    {
        $error = (string) $task->error;

        if (str_contains($error, 'LR_HOST_INSPECTION')) {
            return "Reading {$server->name} isn’t allowed on the server anymore. Run ".self::command($server).' there, then try again.';
        }

        return "{$server->name} couldn’t read its containers".($error === '' ? '.' : ': '.mb_strimwidth($error, 0, 300, '…'));
    }

    /**
     * The importing team's server named by the source.
     *
     * @throws SourceReaderFailed
     */
    private function server(SourceConnection $connection): Server
    {
        $server = $connection->teamId === null ? null : Server::query()
            ->where('team_id', $connection->teamId)
            ->where('public_id', $connection->token)
            ->whereNull('revoked_at')
            ->first();

        if (! $server instanceof Server) {
            throw new SourceReaderFailed(SourceFailureReason::Unauthorized, 'This server isn’t one of the team’s servers anymore.');
        }

        return $server;
    }
}
