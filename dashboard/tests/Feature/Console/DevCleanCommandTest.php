<?php

declare(strict_types=1);

use App\Actions\Api\CreateApiToken;
use App\Data\Audit\AuditActor;
use App\Enums\ApiAbility;
use App\Enums\ApiTokenClient;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\TeamRole;
use App\Enums\VolumeRetirementStatus;
use App\Models\ApiToken;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Project;
use App\Models\Team;
use App\Models\VolumeRetirement;
use Tests\Support\Backups;
use Tests\Support\Projects;

/*
| `launchroom:dev:clean` (`make dev-clean`): what end-to-end runs leave in the
| dev dashboard goes through launchroom's own delete paths.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

test('it refuses outside the local dev environment', function (): void {
    $this->artisan('launchroom:dev:clean')->assertFailed();
});

test('it deletes e2e projects, imports and e2e tokens, and keeps everything else', function (): void {
    app()->detectEnvironment(static fn (): string => 'local');

    [$team, , , $database] = Backups::runningPostgres();
    $e2e = $database->environment->project;
    $e2e->forceFill(['name' => 'e2e-shop', 'slug' => 'e2e-shop'])->save();
    $named = Projects::create($team, 'scratch');
    $kept = Projects::create($team, 'blog');

    $owner = memberOf($team, TeamRole::Owner);
    $source = ImportSource::factory()->create(['team_id' => $team->id, 'created_by' => $owner->id]);
    ImportRun::factory()->forSource($source)->status(ImportRunStatus::Finished)->create(['started_by' => $owner->id]);

    foreach (['cli e2e', 'laptop'] as $name) {
        resolve(CreateApiToken::class)->handle($owner, $team, $name, [ApiAbility::cases()[0]], 7, ApiTokenClient::Cli, AuditActor::system());
    }

    $this->artisan('launchroom:dev:clean', ['--project' => ['scratch'], '--dry-run' => true])->assertSuccessful();
    expect(Project::query()->count())->toBe(3);

    $this->artisan('launchroom:dev:clean', ['--project' => ['scratch']])->assertSuccessful();

    expect(Project::query()->pluck('name')->all())->toBe(['blog'])
        ->and(Project::query()->whereKey([$e2e->id, $named->id])->exists())->toBeFalse()
        ->and(ImportRun::query()->exists())->toBeFalse()
        ->and(ImportSource::query()->exists())->toBeFalse()
        ->and(ApiToken::query()->pluck('name')->all())->toBe(['laptop'])
        // The e2e database's volume skips its retention period.
        ->and(VolumeRetirement::query()->count())->toBeGreaterThan(0)
        ->and(VolumeRetirement::query()->pluck('status')->all())->each->toBe(VolumeRetirementStatus::Requested);

    expect($kept->fresh())->not->toBeNull()
        ->and(Team::query()->whereKey($team->id)->exists())->toBeTrue();
});
