<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Support\Protocol\Grammar;
use InvalidArgumentException;
use Spatie\LaravelData\Data;

/**
 * The database container a `same_host` import reads (protocol
 * SameHostSource, D142): a container (or swarm service) name and the port
 * it serves, never an address. launchroomd resolves it among the foreign
 * containers it lists itself.
 */
final class SameHostSource extends Data
{
    public function __construct(
        public string $name,
        public int $port,
    ) {}

    /**
     * @throws InvalidArgumentException when the name or port isn't valid
     */
    public static function of(string $name, int $port): self
    {
        if (preg_match(Grammar::FOREIGN_OBJECT_NAME, $name) !== 1 || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('A same-server source is a container name and a port.');
        }

        return new self($name, $port);
    }
}
