<?php

declare(strict_types=1);

namespace App\Console\Commands\Servers;

use App\Data\Servers\RunningContainerData;
use App\Enums\DatabaseEngine;
use App\Queries\RunningContainers;
use App\Support\TerminalText;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Names for the containers on this server (docs/11 §2.3, D169).
 *
 * `./launchroom ps`: without a name it reads what Docker says from stdin
 * (`c<TAB>container<TAB>workload<TAB>compose service` and
 * `s<TAB>container<TAB>CPU %<TAB>memory` lines) and prints the table.
 * `./launchroom console NAME`: with a name it prints
 * `container<TAB>engine` ("-" for no managed database) when exactly one
 * container here matches, and otherwise says why not on stderr.
 */
#[Signature('launchroom:containers {name? : A service, project/service, project/environment/service or container name}')]
#[Description('Name the containers on this server, or find the one a service runs in')]
final class ContainersCommand extends Command
{
    /** What launchroom's own containers do. */
    private const array OWN = [
        'caddy' => 'web traffic (Caddy)',
        'buildkit' => 'builds',
        'tailscale' => 'private network',
        'headscale' => 'private network coordinator',
        'zot' => 'image registry',
        'postgres' => 'dashboard database',
        'valkey' => 'dashboard cache',
    ];

    public function handle(RunningContainers $containers): int
    {
        $name = $this->argument('name');

        return is_string($name) ? $this->find($containers, $name) : $this->list($containers);
    }

    private function find(RunningContainers $containers, string $name): int
    {
        $shown = TerminalText::clean($name);
        $found = $containers->matching($name);
        $here = array_values(array_filter($found, static fn (RunningContainerData $c): bool => $c->here));

        if ($here === [] && $found === []) {
            return $this->refuse("No running service or container is called “{$shown}”. To see what runs here: ./launchroom ps");
        }

        if ($here === []) {
            $servers = array_values(array_unique(array_map(static fn (RunningContainerData $c): string => TerminalText::clean($c->serverName), $found)));

            return $this->refuse(TerminalText::clean($found[0]->fullName(), 200).' runs on '.implode(' and ', $servers).', not on this server. Open its Console tab in the dashboard instead.');
        }

        if (count($here) > 1) {
            return $this->refuse(
                "“{$shown}” matches ".count($here).' containers here. Use one of these names:',
                ...array_map(static fn (string $line): string => "  {$line}", TerminalText::table(
                    ['CONTAINER', 'PROJECT / ENVIRONMENT / SERVICE'],
                    array_map(static fn (RunningContainerData $c): array => [$c->container, TerminalText::clean($c->fullName(), 200)], $here),
                )),
            );
        }

        $this->write($here[0]->container."\t".($here[0]->engine instanceof DatabaseEngine ? $here[0]->engine->value : '-'));

        return self::SUCCESS;
    }

    private function list(RunningContainers $containers): int
    {
        $known = [];

        foreach ($containers->all() as $container) {
            $known[$container->container] = $container;
        }

        [$running, $stats] = $this->read();
        $rows = [];

        foreach ($running as $name => [$workload, $service]) {
            $match = $known[$name] ?? null;
            [$cpu, $memory] = $stats[$name] ?? [null, null];
            $names = match (true) {
                $match instanceof RunningContainerData => [$match->project, $match->environment, $match->service],
                $workload !== '' => ['-', '-', 'not known to the dashboard'],
                default => ['launchroom', '-', $this->own($name, $service)],
            };
            $rows[] = [
                'cpu' => $cpu ?? -1.0,
                'memory' => $memory ?? -1,
                'cells' => [
                    ...array_map(static fn (string $value): string => TerminalText::clean($value, 40), $names),
                    $cpu === null ? '-' : number_format($cpu, 2).' cores',
                    $memory === null ? '-' : $this->size($memory),
                    TerminalText::clean($name, 80),
                ],
            ];
        }

        if ($rows === []) {
            $this->write('No launchroom container runs here.');

            return self::SUCCESS;
        }

        usort($rows, static fn (array $a, array $b): int => [$b['cpu'], $b['memory']] <=> [$a['cpu'], $a['memory']]);

        foreach (TerminalText::table(['PROJECT', 'ENVIRONMENT', 'SERVICE', 'CPU', 'MEMORY', 'CONTAINER'], array_column($rows, 'cells')) as $line) {
            $this->write($line);
        }

        return self::SUCCESS;
    }

    /**
     * @return array{array<string, array{string, string}>, array<string, array{float|null, int|null}>}
     */
    private function read(): array
    {
        $running = $stats = [];

        foreach (preg_split('/\R/', (string) stream_get_contents(STDIN, 1 << 20)) ?: [] as $line) {
            $fields = explode("\t", $line);
            $name = $fields[1] ?? '';

            if (count($fields) !== 4 || $name === '') {
                continue;
            }

            if ($fields[0] === 'c') {
                $running[$name] = [$fields[2], $fields[3]];
            } elseif ($fields[0] === 's') {
                $stats[$name] = [$this->cores($fields[2]), $this->bytes($fields[3])];
            }
        }

        return [$running, $stats];
    }

    /** docker stats counts one busy core as 100%. */
    private function cores(string $percent): ?float
    {
        $value = rtrim($percent, '%');

        return is_numeric($value) ? (float) $value / 100 : null;
    }

    /** The used part of "163.4MiB / 512MiB". */
    private function bytes(string $usage): ?int
    {
        if (preg_match('/^([0-9.]+)\s*([KMGT]?)i?B/', $usage, $m) !== 1 || ! is_numeric($m[1])) {
            return null;
        }

        return (int) round((float) $m[1] * 1024 ** (int) strpos(' KMGT', $m[2] === '' ? ' ' : $m[2]));
    }

    private function size(int $bytes): string
    {
        $mb = $bytes / 1024 ** 2;

        return $mb >= 1024 ? number_format($mb / 1024, 1).' GB' : number_format($mb).' MB';
    }

    private function own(string $container, string $service): string
    {
        $name = $service !== '' ? $service : preg_replace('/^lr-system-/', '', $container) ?? $container;

        return self::OWN[$name] ?? $name;
    }

    private function refuse(string ...$lines): int
    {
        foreach ($lines as $line) {
            $this->getOutput()->getErrorStyle()->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        return self::FAILURE;
    }

    /** Raw: a name that looks like a style tag stays text. */
    private function write(string $line): void
    {
        $this->getOutput()->writeln($line, OutputInterface::OUTPUT_RAW);
    }
}
