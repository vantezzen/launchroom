<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceInventory;
use App\Exceptions\DecryptionFailed;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Services\Crypto\SealedColumns;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use JsonException;
use LogicException;
use SensitiveParameter;

/**
 * The one place import secrets are sealed and revealed (docs/25 §7, R50):
 * a source's token, and a run's inventory, value vault and discovery
 * checkpoint, each under the row's own data key. Callers save the row.
 */
final readonly class ImportVault
{
    public function __construct(
        private SealedColumns $sealed,
    ) {}

    /** Seals a new token (with a fresh data key) into the source. */
    public function storeToken(ImportSource $source, #[SensitiveParameter] string $token): void
    {
        $this->sealed->seal($source, 'token', $token, $this->sealed->newKey($source));
    }

    /** Deletes the token (the run that used it ended and the source isn't kept). */
    public function forgetToken(ImportSource $source): void
    {
        $source->token = null;
    }

    /**
     * What a reader needs, with the token revealed for this call only.
     *
     * @throws LogicException when the token was deleted
     * @throws DecryptionFailed
     */
    public function connection(ImportSource $source): SourceConnection
    {
        $token = $this->sealed->reveal($source, 'token') ?? throw new LogicException('The source has no token anymore.');

        return new SourceConnection($source->kind, $token, $source->base_url, $source->scope, $source->allow_private_network, teamId: $source->team_id);
    }

    /** Gives a new run its own data key before it is first saved (its sealed columns start empty). */
    public function prepareRun(ImportRun $run): void
    {
        $this->sealed->newKey($run);
    }

    /**
     * @throws DecryptionFailed
     */
    public function storeInventory(ImportRun $run, SourceInventory $inventory): void
    {
        $this->sealed->seal($run, 'inventory', $inventory->toJson(JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @throws DecryptionFailed
     */
    public function inventory(ImportRun $run): ?SourceInventory
    {
        $json = $this->sealed->reveal($run, 'inventory');

        return $json === null ? null : SourceInventory::from($this->decode($json));
    }

    /**
     * @throws DecryptionFailed
     */
    public function storeValues(ImportRun $run, SealedValues $values): void
    {
        $this->sealed->sealJson($run, 'vault', $values->export());
    }

    /**
     * The run's vault; empty before discovery stored any value.
     *
     * @throws DecryptionFailed
     */
    public function values(ImportRun $run): SealedValues
    {
        return $run->vault === null ? new SealedValues : new SealedValues($this->sealed->revealJson($run, 'vault'));
    }

    /**
     * @throws DecryptionFailed
     */
    public function storeCheckpoint(ImportRun $run, ?DiscoveryCheckpoint $checkpoint): void
    {
        $this->sealed->seal($run, 'checkpoint', $checkpoint?->toJson(JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @throws DecryptionFailed
     */
    public function checkpoint(ImportRun $run): ?DiscoveryCheckpoint
    {
        $json = $this->sealed->reveal($run, 'checkpoint');

        return $json === null ? null : DiscoveryCheckpoint::from($this->decode($json));
    }

    /** Deletes everything read from the source (7 days after the run ended). */
    public function purge(ImportRun $run): void
    {
        $run->forceFill(['inventory' => null, 'vault' => null, 'checkpoint' => null, 'purged_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws DecryptionFailed
     */
    private function decode(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw DecryptionFailed::malformed();
        }

        if (! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw DecryptionFailed::malformed();
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
