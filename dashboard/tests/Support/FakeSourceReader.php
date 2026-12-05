<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Closure;

/**
 * A reader for the run engine's tests: verify and discover answer what the
 * test set, and every call is recorded (tokens included, so tests can check
 * which token a call used).
 */
final class FakeSourceReader implements SourceReader
{
    /** @var list<string> */
    public array $tokens = [];

    /** @var list<DiscoveryCheckpoint|null> */
    public array $checkpoints = [];

    /**
     * @param  Closure(SealedValues): (DiscoveryResult|SourceReaderFailed)  $discover
     */
    public function __construct(
        public SourceAccount|SourceReaderFailed $verify,
        public Closure $discover,
        private readonly ImportSourceKind $kind = ImportSourceKind::Dokploy,
    ) {}

    public static function install(self $reader): self
    {
        app()->instance(SourceReaderRegistry::class, new SourceReaderRegistry([$reader]));

        return $reader;
    }

    public function kind(): ImportSourceKind
    {
        return $this->kind;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $this->tokens[] = $connection->token;

        if ($this->verify instanceof SourceReaderFailed) {
            throw $this->verify;
        }

        return $this->verify;
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $this->tokens[] = $connection->token;
        $this->checkpoints[] = $checkpoint;
        $progress->report(DiscoveryPhase::Projects, 1, 2);
        $result = ($this->discover)($values);

        if ($result instanceof SourceReaderFailed) {
            throw $result;
        }

        return $result;
    }
}
