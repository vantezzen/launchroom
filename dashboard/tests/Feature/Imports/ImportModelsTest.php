<?php

declare(strict_types=1);

use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\TeamRole;
use App\Exceptions\InvalidStatusTransition;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Crypto\SealedColumns;
use Illuminate\Support\Facades\Gate;
use Tests\Support\Projects;

beforeEach(function (): void {
    Projects::useTestKek();
});

test('public ids use the import prefixes', function (): void {
    $item = ImportRunItem::factory()->create();

    expect($item->public_id)->toStartWith('iri_')
        ->and($item->run->public_id)->toStartWith('irn_')
        ->and(ImportSource::factory()->create()->public_id)->toStartWith('isr_');
});

test('both sealed models are rotated with the KEK', function (): void {
    expect(SealedColumns::MODELS)->toContain(ImportSource::class, ImportRun::class);
});

test('a run moves through its lifecycle and stamps when it started and ended', function (): void {
    $run = ImportRun::factory()->create();

    expect($run->status)->toBe(ImportRunStatus::Discovering);

    $run->transitionTo(ImportRunStatus::Planning);
    $run->transitionTo(ImportRunStatus::Running);
    expect($run->started_at)->not->toBeNull();

    $run->transitionTo(ImportRunStatus::NeedsYou);
    $run->transitionTo(ImportRunStatus::FinishedWithIssues, 'One database was skipped.');
    expect($run->finished_at)->not->toBeNull()
        ->and($run->error)->toBe('One database was skipped.');

    // A retried item reopens it.
    $run->transitionTo(ImportRunStatus::Running);
    expect($run->finished_at)->toBeNull()->and($run->error)->toBeNull();

    $run->transitionTo(ImportRunStatus::Finished);
    expect(fn () => $run->transitionTo(ImportRunStatus::Running))->toThrow(InvalidStatusTransition::class)
        ->and($run->status->isOpen())->toBeFalse();
});

test('a discovering run can only be planned or cancelled', function (): void {
    expect(ImportRunStatus::Discovering->allowedTransitions())->toBe([ImportRunStatus::Planning, ImportRunStatus::Cancelled])
        ->and(ImportRunStatus::terminal())->toBe([ImportRunStatus::Finished, ImportRunStatus::Cancelled]);
});

test('every item kind walks its own steps in order and nothing else', function (ImportItemKind $kind): void {
    $item = ImportRunItem::factory()->kind($kind)->create();
    $steps = $kind->steps();

    expect($item->step)->toBe($steps[0]);

    foreach (array_slice($steps, 1) as $step) {
        $item->advanceTo($step);
    }

    expect($item->refresh()->step)->toBe($steps[count($steps) - 1])
        ->and($item->step->isTerminal())->toBeTrue();
})->with(ImportItemKind::cases());

test('steps can’t be skipped or borrowed from another kind', function (): void {
    $item = ImportRunItem::factory()->kind(ImportItemKind::Database)->create();

    expect(fn () => $item->advanceTo(ImportItemStep::Verify))->toThrow(InvalidStatusTransition::class)
        ->and(fn () => $item->advanceTo(ImportItemStep::Deploy))->toThrow(LogicException::class)
        ->and($item->refresh()->step)->toBe(ImportItemStep::Reach);
});

test('a failed item remembers its step, and a retry continues there with one attempt more', function (): void {
    $item = ImportRunItem::factory()->kind(ImportItemKind::Database)->create();
    $item->transitionTo(ImportItemStatus::Running);
    $item->advanceTo(ImportItemStep::Copy);
    $item->transitionTo(ImportItemStatus::Failed, 'The dump was refused: Postgres 18 is newer than 17.');

    expect($item->failed_step)->toBe('copy')
        ->and($item->message)->toBe('The dump was refused: Postgres 18 is newer than 17.')
        ->and($item->finished_at)->toBeNull();

    $item->transitionTo(ImportItemStatus::Pending);
    expect($item->refresh()->attempts)->toBe(1)
        ->and($item->failed_step)->toBeNull()
        ->and($item->step)->toBe(ImportItemStep::Copy);

    $item->transitionTo(ImportItemStatus::Skipped);
    expect($item->finished_at)->not->toBeNull()
        ->and($item->status->isSettled())->toBeTrue()
        ->and(fn () => $item->transitionTo(ImportItemStatus::Running))->toThrow(InvalidStatusTransition::class);
});

test('only owners and admins of the team use import sources and runs', function (TeamRole $role, bool $allowed): void {
    $team = Team::factory()->create();
    $user = memberOf($team, $role);
    $source = ImportSource::factory()->create(['team_id' => $team->id]);
    $run = ImportRun::factory()->forSource($source)->status(ImportRunStatus::Planning)->create();
    $item = ImportRunItem::factory()->create(['import_run_id' => $run->id, 'team_id' => $team->id]);
    $gate = Gate::forUser($user);

    expect([
        $gate->allows('viewAny', [ImportSource::class, $team]),
        $gate->allows('create', [ImportSource::class, $team]),
        $gate->allows('view', $source),
        $gate->allows('update', $source),
        $gate->allows('delete', $source),
        $gate->allows('viewAny', [ImportRun::class, $team]),
        $gate->allows('create', [ImportRun::class, $team]),
        $gate->allows('view', $run),
        $gate->allows('update', $run),
        $gate->allows('cancel', $run),
        $gate->allows('view', $item),
        $gate->allows('update', $item),
    ])->each->toBe($allowed);
})->with([
    'owner' => [TeamRole::Owner, true],
    'admin' => [TeamRole::Admin, true],
    'developer' => [TeamRole::Developer, false],
    'viewer' => [TeamRole::Viewer, false],
]);

test('another team’s owner can’t see or touch a team’s imports', function (): void {
    $source = ImportSource::factory()->create();
    $run = ImportRun::factory()->forSource($source)->create();
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $gate = Gate::forUser($stranger);

    expect($gate->allows('view', $source))->toBeFalse()
        ->and($gate->allows('delete', $source))->toBeFalse()
        ->and($gate->allows('view', $run))->toBeFalse()
        ->and($gate->allows('update', $run))->toBeFalse()
        ->and($source->team->importSources()->pluck('id')->all())->toBe([$source->id])
        ->and($source->team->importRuns()->pluck('id')->all())->toBe([$run->id]);
});

test('a finished run can’t be cancelled', function (): void {
    $team = Team::factory()->create();
    $owner = memberOf($team, TeamRole::Owner);
    $run = ImportRun::factory()->status(ImportRunStatus::Finished)->create(['team_id' => $team->id]);

    expect(Gate::forUser($owner)->allows('cancel', $run))->toBeFalse();
});
