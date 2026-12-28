<?php

declare(strict_types=1);

use App\Actions\Daemons\StoreLogBatch;
use App\Actions\Servers\RecordWorkloadEvents;
use App\Data\Logs\LogEntryData;
use App\Data\Logs\LogQueryData;
use App\Data\Protocol\V1\LogBatch;
use App\Data\Protocol\V1\Tasks\LogsSpec;
use App\Data\Protocol\V1\WorkloadEvent;
use App\Enums\DaemonTaskPurpose;
use App\Enums\LogSourceKind;
use App\Models\Deployment;
use App\Models\LogChunk;
use App\Models\Placement;
use App\Queries\DeploymentLogs;
use App\Queries\LogSearch;
use App\Services\Tasks\DaemonTasks;
use App\Support\Logs\LogLineTime;
use App\Support\Logs\LogScope;
use Tests\Support\DeploymentUi;
use Tests\Support\LogChunks;
use Tests\Support\Projects;

/*
| The log explorer shows each line once and in order (D178): copies of a
| container's output (startup, live tails, a batch sent again, an exit's last
| lines) are recognised when they arrive, lines are sorted by their own time,
| and following with a cursor neither skips nor repeats lines.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->world = DeploymentUi::make();
    $this->deployment = $this->world->latest($this->world->web);
    $this->placement = Placement::query()->where('deployment_id', $this->deployment->id)->firstOrFail();
});

/** `$offset` seconds from now with nanoseconds, like Docker's log times. */
function dockerTime(int $offset, int $nanos = 123456789): string
{
    return now()->utc()->addSeconds($offset)->format('Y-m-d\TH:i:s').'.'.str_pad((string) $nanos, 9, '0', STR_PAD_LEFT).'Z';
}

/**
 * @param  list<array{time: string, text: string, stream?: string, step?: string}>  $lines
 */
function shipLines(DeploymentUi $world, LogSourceKind $kind, string $id, int $seq, array $lines): void
{
    resolve(StoreLogBatch::class)->handle($world->server, LogBatch::validateAndCreate(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LogBatch', 'chunks' => [[
        'source' => ['kind' => $kind->value, 'id' => $id], 'seq' => $seq,
        'lines' => array_map(static fn (array $line): array => ['stream' => 'stdout', ...$line], $lines),
    ]]]));
}

function liveTail(DeploymentUi $world, Deployment $deployment, string $workload): string
{
    $task = resolve(DaemonTasks::class)->create($world->team->id, new LogsSpec(workload: $workload, tail: 200, follow: true), 300,
        pin: $world->server, purpose: DaemonTaskPurpose::LogTail, deploymentId: $deployment->id);
    $task->forceFill(['server_id' => $world->server->id])->save();

    return $task->public_id;
}

/**
 * @return list<string>
 */
function explorerTexts(DeploymentUi $world, LogQueryData $query = new LogQueryData(source: 'runtime')): array
{
    return array_values(array_filter(
        array_map(static fn (LogEntryData $entry): string => $entry->message, resolve(LogSearch::class)->page(LogScope::environment($world->production), $query)->entries),
        static fn (string $text): bool => str_starts_with($text, 'GET'),
    ));
}

test('the same output from startup, shipping, a resent batch and two live tails is stored once', function (): void {
    $lines = [
        ['time' => dockerTime(-30, 1), 'text' => 'GET /a 404'],
        ['time' => dockerTime(-20, 2), 'text' => 'GET /b 404'],
    ];
    $newer = ['time' => dockerTime(-10, 3), 'text' => 'GET /c 404'];
    $workload = $this->placement->workload_id;

    shipLines($this->world, LogSourceKind::Workload, $workload, 1, array_map(static fn (array $line): array => [...$line, 'step' => 'startup'], $lines));
    // An older launchroomd starts again from the beginning, under another seq.
    shipLines($this->world, LogSourceKind::Workload, $workload, 2, $lines);
    shipLines($this->world, LogSourceKind::Task, liveTail($this->world, $this->deployment, $workload), 1, [...$lines, $newer]);
    shipLines($this->world, LogSourceKind::Workload, $workload, 3, [$newer]);
    shipLines($this->world, LogSourceKind::Task, liveTail($this->world, $this->deployment, $workload), 1, [...$lines, $newer]);

    expect(explorerTexts($this->world))->toBe(['GET /a 404', 'GET /b 404', 'GET /c 404'])
        ->and(resolve(LogSearch::class)->page(LogScope::environment($this->world->production), new LogQueryData(q: 'get'))->matches)->toBe(3);
});

test('equal lines printed at different times, and by other replicas, all stay', function (): void {
    $time = dockerTime(-5);
    $workload = $this->placement->workload_id;

    shipLines($this->world, LogSourceKind::Workload, $workload, 1, [['time' => $time, 'text' => 'GET / 200'], ['time' => dockerTime(-4), 'text' => 'GET / 200']]);
    shipLines($this->world, LogSourceKind::Workload, $workload, 2, [['time' => dockerTime(-3), 'text' => 'GET / 200'], ['time' => $time, 'text' => 'GET / 201']]);

    expect(explorerTexts($this->world))->toHaveCount(4);
});

test('the last lines of an exit show once in the explorer and stay in the deployment log', function (): void {
    $lines = [['time' => dockerTime(-8), 'stream' => 'stdout', 'text' => 'GET /boom 500']];
    $exit = fn (int $seq): WorkloadEvent => WorkloadEvent::validateAndCreate([
        'seq' => $seq, 'workload' => $this->placement->workload_id, 'at' => dockerTime(-7), 'kind' => 'exited', 'exitCode' => 1, 'output' => $lines,
    ]);

    shipLines($this->world, LogSourceKind::Workload, $this->placement->workload_id, 1, $lines);
    resolve(RecordWorkloadEvents::class)->handle($this->world->server, [$exit(1)]);

    expect(explorerTexts($this->world))->toBe(['GET /boom 500']);

    // Runtime lines expire first; the exit keeps its output.
    LogChunk::query()->where('runtime', true)->delete();
    expect(collect(resolve(DeploymentLogs::class)->page($this->deployment)->lines)->pluck('text'))->toContain('GET /boom 500');
});

test('lines are sorted by their own time, not by when they were stored', function (): void {
    $workload = $this->placement->workload_id;
    $second = now()->utc()->subSeconds(20)->format('Y-m-d\TH:i:s');

    // Stored first, printed last; Go drops trailing zeros of the fraction.
    shipLines($this->world, LogSourceKind::Workload, $workload, 1, [['time' => $second.'.9Z', 'text' => 'GET 4']]);
    shipLines($this->world, LogSourceKind::Workload, $workload, 2, [['time' => $second.'Z', 'text' => 'GET 1'], ['time' => $second.'.000000002Z', 'text' => 'GET 2'], ['time' => $second.'.000000002Z', 'text' => 'GET 3']]);

    expect(explorerTexts($this->world))->toBe(['GET 1', 'GET 2', 'GET 3', 'GET 4']);

    $export = resolve(LogSearch::class)->export(LogScope::environment($this->world->production), new LogQueryData(q: 'get'));
    expect(array_map(static fn (LogEntryData $entry): string => $entry->message, $export))->toBe(['GET 1', 'GET 2', 'GET 3', 'GET 4']);
});

test('following with the cursor returns every line once, also when more arrive than one page holds', function (): void {
    $store = function (int $seq): void {
        LogChunks::create([
            'team_id' => $this->world->team->id, 'server_id' => $this->world->server->id, 'deployment_id' => $this->deployment->id,
            'source_kind' => LogSourceKind::Workload, 'source_id' => $this->placement->workload_id, 'seq' => $seq,
            // Later chunks hold earlier lines: order must not decide what a page holds.
            'lines' => array_map(static fn (int $i): array => ['time' => dockerTime(-60 - $seq, $i), 'stream' => 'stdout', 'text' => "GET {$seq}/{$i}"], range(1, 2000)),
        ]);
    };
    $store(1);
    $scope = LogScope::environment($this->world->production);
    $cursor = resolve(LogSearch::class)->page($scope, new LogQueryData(q: 'get'))->cursor;

    array_map($store, [2, 3, 4, 5]);
    $seen = [];
    $pages = 0;

    do {
        $page = resolve(LogSearch::class)->page($scope, new LogQueryData(after: $cursor, q: 'get'));
        $cursor = $page->cursor;
        $seen = [...$seen, ...array_map(static fn (LogEntryData $entry): string => $entry->message, $page->entries)];
        $pages++;
    } while ($page->truncated);

    expect($pages)->toBe(2)
        ->and($seen)->toHaveCount(8000)
        ->and(array_unique($seen))->toHaveCount(8000)
        ->and(resolve(LogSearch::class)->page($scope, new LogQueryData(after: $cursor, q: 'get'))->entries)->toBe([]);
});

test('line times sort as text whatever their precision and offset', function (): void {
    expect(LogLineTime::sortKey('2026-12-28T10:00:05Z'))->toBe('2026-12-28T10:00:05.000000000')
        ->and(LogLineTime::sortKey('2026-12-28T11:00:05.5+01:00'))->toBe('2026-12-28T10:00:05.500000000')
        ->and(LogLineTime::sortKey('yesterday'))->toBeNull();
});
