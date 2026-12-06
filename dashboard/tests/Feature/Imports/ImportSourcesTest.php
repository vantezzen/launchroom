<?php

declare(strict_types=1);

use App\Actions\Imports\AdvanceImportRuns;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\TeamRole;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\AuditEvent;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Imports\ImportVault;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSourceReader;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;

/*
| Connecting a platform and reading it (D134, docs/25 §2): the token is
| checked first and sealed, the source is read on the long lane, a rate
| limit pauses with a checkpoint, a revoked token asks for a new one.
*/

beforeEach(function (): void {
    Projects::useTestKek();
});

const IST_TOKEN = 'dokploy-api-key-0123456789';

function istInventory(SealedValues $values): SourceInventory
{
    return new SourceInventory(ImportSourceKind::Dokploy, 'acme', '2026-12-05T10:00:00+00:00', [ImportRuns::shop($values)]);
}

function istReader(?Closure $discover = null, SourceAccount|SourceReaderFailed|null $verify = null): FakeSourceReader
{
    return FakeSourceReader::install(new FakeSourceReader(
        $verify ?? new SourceAccount('acme', 'org_1'),
        $discover ?? static fn (SealedValues $values): DiscoveryResult => DiscoveryResult::complete(istInventory($values)),
    ));
}

test('connecting checks the token, seals it, reads the source and plans with the default choices', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $reader = istReader();

    $response = $this->actingAs($owner)->post(route('imports.sources.store'), [
        'kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com/',
    ])->assertSessionHasNoErrors();

    $source = ImportSource::query()->sole();
    $run = ImportRun::query()->sole();
    $response->assertRedirect(route('imports.show', $run));

    expect($reader->tokens)->toBe([IST_TOKEN, IST_TOKEN])
        ->and($source->base_url)->toBe('https://panel.example.com')
        ->and($source->account)->toBe('acme')
        ->and($source->scope)->toBe('org_1')
        ->and($source->getRawOriginal('token'))->not->toContain(IST_TOKEN)
        ->and(resolve(ImportVault::class)->connection($source)->token)->toBe(IST_TOKEN)
        ->and($run->status)->toBe(ImportRunStatus::Planning)
        ->and($run->plan?->projects)->toHaveCount(1)
        ->and(json_encode(DB::table('import_sources')->get()))->not->toContain(IST_TOKEN)
        ->and(json_encode(DB::table('import_runs')->get()))->not->toContain(ImportRuns::SECRET)
        ->and(json_encode(DB::table('audit_events')->get()))->not->toContain(IST_TOKEN)
        ->and(AuditEvent::query()->where('action', 'import.source_connected')->exists())->toBeTrue();
});

test('a source label doesn’t repeat the platform when the account is named like it', function (): void {
    [, , , $owner] = ImportRuns::team();
    istReader(verify: new SourceAccount('Dokploy'));

    $this->actingAs($owner)->post(route('imports.sources.store'), [
        'kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com/',
    ])->assertSessionHasNoErrors();

    expect(ImportSource::query()->sole()->label)->toBe('Dokploy');
});

test('a token without the scopes the import needs fails in place, naming each scope', function (): void {
    [, , , $owner] = ImportRuns::team();
    istReader(verify: new SourceAccount('acme', missing: [new MissingScope('read:sensitive', 'to read variable values')]));

    $this->actingAs($owner)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com'])
        ->assertSessionHasErrors(['token', 'scopes.0' => 'read:sensitive: to read variable values']);

    expect(ImportSource::query()->exists())->toBeFalse()->and(ImportRun::query()->exists())->toBeFalse();
});

test('a refused token or an unreachable panel is a field error with the reader’s sentence', function (): void {
    [, , , $owner] = ImportRuns::team();
    istReader(verify: new SourceReaderFailed(SourceFailureReason::Unauthorized, 'Dokploy refused the API key. Create a new one and paste it again.'));
    $this->actingAs($owner)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com'])
        ->assertSessionHasErrors(['token' => 'Dokploy refused the API key. Create a new one and paste it again.']);

    istReader(verify: new SourceReaderFailed(SourceFailureReason::Unreachable, 'panel.example.com doesn’t answer.'));
    $this->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com'])
        ->assertSessionHasErrors(['baseUrl' => 'panel.example.com doesn’t answer.']);

    $this->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'http://panel.example.com'])->assertSessionHasErrors('baseUrl');
    $this->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://user:pass@panel.example.com'])->assertSessionHasErrors('baseUrl');
    $this->post(route('imports.sources.store'), ['kind' => 'heroku', 'token' => IST_TOKEN])->assertSessionHasErrors('kind');
});

test('only an instance owner lets a panel on a private network be reached', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    istReader();

    $this->actingAs($owner)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'http://10.0.0.5:3000', 'allowPrivateNetwork' => true])
        ->assertSessionHasErrors('allowPrivateNetwork');

    $owner->forceFill(['is_instance_owner' => true])->save();
    $this->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'http://10.0.0.5:3000', 'allowPrivateNetwork' => true])->assertSessionHasNoErrors();

    expect(ImportSource::query()->sole()->allow_private_network)->toBeTrue();
});

test('members who may not import, and other teams, can’t connect or use a source', function (TeamRole $role): void {
    [$team, , , $owner] = ImportRuns::team();
    istReader();
    $member = memberOf($team, $role);
    $source = ImportSource::factory()->create(['team_id' => $team->id]);

    $this->actingAs($member)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com'])->assertForbidden();
    $this->put(route('imports.sources.token', $source), ['token' => IST_TOKEN])->assertForbidden();
    $this->delete(route('imports.sources.destroy', $source))->assertForbidden();
    $this->post(route('imports.sources.runs.store', $source))->assertForbidden();

    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $this->actingAs($stranger)->delete(route('imports.sources.destroy', $source))->assertNotFound();
    expect(ImportSource::query()->count())->toBe(1)->and($owner->id)->not->toBe($stranger->id);
})->with(['developer' => [TeamRole::Developer], 'viewer' => [TeamRole::Viewer]]);

test('a rate limit pauses reading with a checkpoint; the tick continues it when the time came', function (): void {
    [, , , $owner] = ImportRuns::team();
    $calls = 0;
    $resume = CarbonImmutable::now()->addMinutes(20)->startOfSecond();
    $reader = istReader(static function (SealedValues $values) use (&$calls, $resume): DiscoveryResult {
        $calls++;
        $values->seal('read-before-the-pause');

        return $calls === 1 ? DiscoveryResult::paused(new DiscoveryCheckpoint(['next' => 'cursor-2'], 40, 100), $resume) : DiscoveryResult::complete(istInventory($values));
    });

    $this->actingAs($owner)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com']);
    $run = ImportRun::query()->sole();

    expect($run->status)->toBe(ImportRunStatus::Discovering)
        ->and($run->resume_at?->equalTo($resume))->toBeTrue()
        ->and($run->discovery['done'] ?? null)->toBe(40)
        ->and(resolve(ImportVault::class)->checkpoint($run)?->state)->toBe(['next' => 'cursor-2']);

    $this->get(route('imports.show', $run))->assertInertia(fn ($page) => $page->component('imports/discover')->where('resumeAt', $resume->toIso8601ZuluString())->where('failure', null));

    resolve(AdvanceImportRuns::class)->handle();
    expect($calls)->toBe(1);

    $this->travel(21)->minutes();
    resolve(AdvanceImportRuns::class)->handle();

    expect($calls)->toBe(2)
        ->and($reader->checkpoints[1]?->state)->toBe(['next' => 'cursor-2'])
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Planning)
        ->and(resolve(ImportVault::class)->values($run)->refs())->toContain('v1');
});

test('a token revoked while reading stops with Reconnect; a new token continues from the checkpoint', function (): void {
    [, , , $owner] = ImportRuns::team();
    $calls = 0;
    $reader = istReader(static function (SealedValues $values) use (&$calls): DiscoveryResult|SourceReaderFailed {
        $calls++;

        return match ($calls) {
            1 => DiscoveryResult::paused(new DiscoveryCheckpoint(['next' => 'cursor-2'], 1, 2), CarbonImmutable::now()->addMinute()),
            2 => new SourceReaderFailed(SourceFailureReason::Unauthorized, 'Dokploy refused the API key. It may have been deleted.'),
            default => DiscoveryResult::complete(istInventory($values)),
        };
    });

    $this->actingAs($owner)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com']);
    $run = ImportRun::query()->sole();
    $this->travel(2)->minutes();
    resolve(AdvanceImportRuns::class)->handle();

    expect($run->refresh()->error)->toBe('Dokploy refused the API key. It may have been deleted.');
    $this->get(route('imports.show', $run))->assertInertia(fn ($page) => $page->component('imports/discover')
        ->where('failure', 'unauthorized')
        ->where('reconnect', true));

    // A stopped reading isn't retried by the tick.
    resolve(AdvanceImportRuns::class)->handle();
    expect($calls)->toBe(2);

    $this->put(route('imports.sources.token', $run->source), ['token' => 'a-brand-new-api-key-42'])->assertSessionHasNoErrors();

    expect($run->refresh()->status)->toBe(ImportRunStatus::Planning)
        ->and($reader->tokens)->toContain('a-brand-new-api-key-42')
        ->and($reader->checkpoints[2]?->state)->toBe(['next' => 'cursor-2']);
});

test('a source being read can’t be removed; afterwards it can', function (): void {
    [, , , $owner] = ImportRuns::team();
    istReader(static fn (): DiscoveryResult => DiscoveryResult::paused(new DiscoveryCheckpoint([], 0), CarbonImmutable::now()->addHour()));
    $this->actingAs($owner)->post(route('imports.sources.store'), ['kind' => 'dokploy', 'token' => IST_TOKEN, 'baseUrl' => 'https://panel.example.com']);
    $source = ImportSource::query()->sole();

    $this->delete(route('imports.sources.destroy', $source))->assertSessionHasErrors();
    expect(ImportSource::query()->exists())->toBeTrue();

    $this->post(route('imports.cancel', ImportRun::query()->sole()))->assertSessionHasNoErrors();
    $this->delete(route('imports.sources.destroy', $source))->assertSessionHasNoErrors();

    expect(ImportSource::query()->exists())->toBeFalse()
        ->and(ImportRun::query()->sole()->source_label)->toBe($source->label)
        ->and(AuditEvent::query()->where('action', 'import.source_removed')->exists())->toBeTrue();
});

test('a kept source starts another reading without a token', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    istReader();
    $source = ImportSource::factory()->create(['team_id' => $team->id, 'keep' => true]);

    $this->actingAs($owner)->post(route('imports.sources.runs.store', $source))->assertSessionHasNoErrors();

    expect(ImportRun::query()->where('import_source_id', $source->id)->sole()->status)->toBe(ImportRunStatus::Planning);
});
