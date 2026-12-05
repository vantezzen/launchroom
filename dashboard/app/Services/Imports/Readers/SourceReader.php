<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Reads one platform into a SourceInventory (docs/25 §2.2). Read only:
 * a reader never changes anything at the source. HTTP goes through
 * SafeHttpClient (fixed hosts for hosted platforms, the user's address with
 * the owner-only LAN override for self-hosted panels, R5), only documented
 * endpoints, bounded responses.
 *
 * Every value it reads goes into `$values` the moment it is read; the
 * inventory and the checkpoint carry refs only.
 */
interface SourceReader
{
    public function kind(): ImportSourceKind;

    /**
     * Checks the token with one cheap read: whose it is and which scopes
     * the import still lacks.
     *
     * @throws SourceReaderFailed
     */
    public function verify(SourceConnection $connection): SourceAccount;

    /**
     * Reads the source, from `$checkpoint` when a paused discovery
     * continues. Values read are sealed into `$values` (the same vault is
     * passed again on resume). A rate limit ends the call with
     * DiscoveryResult::paused() instead of waiting.
     *
     * @throws SourceReaderFailed
     */
    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult;
}
