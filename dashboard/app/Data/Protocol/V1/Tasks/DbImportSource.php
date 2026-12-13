<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\Sealed;
use InvalidArgumentException;
use Spatie\LaravelData\Data;

/**
 * Where a database import reads from (protocol DbImportSource): an uploaded
 * file, a connection URL, a dump file at an https URL (`remote_file`,
 * D134) with a size cap, or a database container of another platform on
 * the same server (`same_host`, D142: the URL carries only its login and
 * database; launchroomd finds the container by name), or another database
 * workload of the same server (`workload`, D148). Every URL is sealed
 * to the server (a TaskEnv holding exactly SOURCE_URL,
 * App\Support\Crypto\TaskSealer).
 */
final class DbImportSource extends Data
{
    /** One remote file is at most 1 TiB (protocol MaxTransferBytes). */
    public const int MAX_REMOTE_BYTES = 1 << 40;

    /**
     * @param  'file'|'url'|'remote_file'|'same_host'|'workload'  $kind
     */
    public function __construct(
        public string $kind,
        public ?TransferRef $file = null,
        public ?Sealed $url = null,
        public ?int $maxBytes = null,
        public ?SameHostSource $sameHost = null,
        /** `workload`: another database workload of the same server and environment, every database copied and verified (D148). */
        public ?string $workload = null,
    ) {}

    /**
     * The old major version's workload of an upgrade (D148).
     */
    public static function workload(string $workloadId): self
    {
        return new self('workload', workload: $workloadId);
    }

    public static function file(TransferRef $file): self
    {
        return new self('file', file: $file);
    }

    public static function url(string $sealedUrl): self
    {
        return new self('url', url: new Sealed($sealedUrl));
    }

    /**
     * @param  string  $sealedUrl  the connection URL (its login and database) sealed to the server and task
     */
    public static function sameHost(string $sealedUrl, SameHostSource $source): self
    {
        return new self('same_host', url: new Sealed($sealedUrl), sameHost: $source);
    }

    /**
     * @param  string  $sealedUrl  the https URL sealed to the server and task
     * @param  int  $maxBytes  the largest file the server downloads
     *
     * @throws InvalidArgumentException when the cap is out of range
     */
    public static function remoteFile(string $sealedUrl, int $maxBytes): self
    {
        if ($maxBytes < 1 || $maxBytes > self::MAX_REMOTE_BYTES) {
            throw new InvalidArgumentException('A remote file is capped between 1 byte and 1 TiB.');
        }

        return new self('remote_file', url: new Sealed($sealedUrl), maxBytes: $maxBytes);
    }
}
