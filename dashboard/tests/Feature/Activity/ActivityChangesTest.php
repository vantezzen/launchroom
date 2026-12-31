<?php

declare(strict_types=1);

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Domains\AddDomain;
use App\Actions\Domains\RemoveDomain;
use App\Actions\Projects\DeleteProject;
use App\Actions\Services\RemoveService;
use App\Actions\Variables\CreateVariable;
use App\Actions\Variables\DeleteVariable;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Projects\DeleteProjectData;
use App\Data\Variables\VariableInput;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Models\Deployment;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\Audit\AuditNames;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| Activity's changes (D177): variables, domains, services and projects with
| who changed them, read from the audit log. Names come from the entry, so a
| deleted project stays readable; values never appear.
*/

beforeEach(fn () => Projects::useTestKek());

function changedBy(User $user): AuditActor
{
    return new AuditActor(ActorType::User, $user->id, '127.0.0.1', 'test');
}

/**
 * @return list<array<string, mixed>>
 */
function feed(TestResponse $response): array
{
    $page = $response->assertOk()->viewData('page');

    return array_values(collect($page['props']['groups'] ?? $page['props']['entries'])->flatMap(static fn (array $row): array => $row['entries'] ?? [$row])->all());
}

function webOf(DeploymentUi $world): ServiceInstance
{
    return ServiceInstance::query()->where('service_id', $world->web->id)->where('environment_id', $world->production->id)->sole();
}

test('variable, domain and service changes show who made them and never a value', function (): void {
    $world = DeploymentUi::make();
    $ada = $world->member(TeamRole::Developer);
    $ada->forceFill(['name' => 'Ada'])->save();
    $actor = changedBy($ada);
    // Variables written with their service fold into "added web".
    $this->travel(1)->minutes();

    $variable = resolve(CreateVariable::class)->handle($world->project, $world->web, VariableInput::from(['key' => 'API_TOKEN', 'value' => 'tok_never_shown', 'type' => 'secret', 'targets' => [['environmentId' => $world->production->public_id]]]), $ada, $actor);
    resolve(DeleteVariable::class)->handle($variable, $actor);
    $domain = resolve(AddDomain::class)->handle(webOf($world), 'shop.example.com', $actor);
    resolve(RemoveDomain::class)->handle($domain, $actor);
    resolve(RemoveService::class)->handle(webOf($world), $actor);

    $response = $this->actingAs($world->member(TeamRole::Viewer))->get(route('activity.index', ['kind' => 'changes']));
    $mine = collect(feed($response))->where('actor', 'Ada');

    expect($mine->pluck('title')->all())->toBe([
        'removed web from production',
        'removed shop.example.com from web',
        'added shop.example.com to web',
        'removed API_TOKEN from web',
        'added API_TOKEN to web',
    ])->and($mine->pluck('kind')->unique()->values()->all())->toBe(['service', 'domain', 'variable'])
        ->and($mine->pluck('projectName')->unique()->values()->all())->toBe([$world->project->name])
        ->and($response->getContent())->not->toContain('tok_never_shown');
});

test('a deleted project stays readable with who deleted it, and links nowhere', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $ada = $world->member(TeamRole::Admin);
    $ada->forceFill(['name' => 'Ada'])->save();
    $name = $world->project->name;
    resolve(AddDomain::class)->handle(webOf($world), 'shop.example.com', changedBy($ada));
    resolve(DeleteProject::class)->handle($world->project, new DeleteProjectData(confirmName: $name), changedBy($ada));

    expect(Project::query()->whereKey($world->project->id)->exists())->toBeFalse();

    $entries = collect(feed($this->actingAs($ada)->get(route('activity.index'))));
    $deleted = $entries->firstWhere('title', "deleted the project {$name}");
    $domain = $entries->firstWhere('title', 'added shop.example.com to web');

    expect($deleted)->toMatchArray(['actor' => 'Ada', 'projectName' => $name, 'href' => null, 'topic' => 'removed'])
        ->and($domain)->toMatchArray(['actor' => 'Ada', 'projectName' => $name, 'href' => null]);
});

test('filters by person and project; a person of another team changes nothing', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();
    $ada = $world->member(TeamRole::Developer);
    $grace = $world->member(TeamRole::Developer);
    $stranger = $other->member(TeamRole::Developer);
    $second = Projects::create($world->team, 'Second');
    $service = Projects::image($second, 'second');
    $of = static fn (User $user, DeploymentUi $in): string => Membership::query()->where('user_id', $user->id)->where('team_id', $in->team->id)->sole()->public_id;

    resolve(AddDomain::class)->handle(webOf($world), 'ada.example.com', changedBy($ada));
    resolve(AddDomain::class)->handle(ServiceInstance::query()->where('service_id', $service->id)->sole(), 'grace.example.com', changedBy($grace));
    resolve(AddDomain::class)->handle(webOf($other), 'stranger.example.com', changedBy($stranger));

    $titles = fn (array $query): string => collect(feed($this->actingAs($ada)->get(route('activity.index', $query))))->pluck('title')->implode('|');

    expect($titles([]))->toContain('ada.example.com')->toContain('grace.example.com')->not->toContain('stranger.example.com')
        ->and($titles(['person' => $of($ada, $world)]))->toContain('ada.example.com')->not->toContain('grace.example.com')
        ->and($titles(['project' => $second->public_id]))->toContain('grace.example.com')->not->toContain('ada.example.com')
        ->and($titles(['person' => $of($stranger, $other)]))->not->toContain('stranger.example.com');

    // The project page filters by person too.
    $page = collect(feed($this->actingAs($ada)->get(route('projects.activity', [$world->project->public_id, 'person' => $of($grace, $world)]))))->pluck('title')->implode('|');
    expect($page)->not->toContain('example.com');
});

test('a former member keeps their entries', function (): void {
    $world = DeploymentUi::make();
    // The audit log keeps the id of an account that is gone.
    resolve(RecordAuditEvent::class)->handle(new AuditEntryData(
        action: AuditAction::DomainAdded,
        actor: new AuditActor(ActorType::User, 999_999),
        teamId: $world->team->id,
        subjectType: 'domain',
        meta: [...AuditNames::instance(webOf($world)), 'hostname' => 'shop.example.com'],
    ));

    $entry = collect(feed($this->actingAs($world->member(TeamRole::Viewer))->get(route('activity.index'))))->firstWhere('title', 'added shop.example.com to web');
    expect($entry['actor'])->toBe('A former member');
});

test('more deployments don’t add queries', function (): void {
    $world = DeploymentUi::make();
    $user = $world->member(TeamRole::Viewer);
    $first = Deployment::query()->where('service_instance_id', webOf($world)->id)->latest('id')->firstOrFail();
    $deploy = static function (int $count) use ($first): void {
        for ($i = 1; $i <= $count; $i++) {
            $first->replicate(['public_id'])->forceFill(['status' => DeploymentStatus::Failed, 'public_id' => PublicId::generate('dpl'), 'commit_sha' => sha1("{$count}-{$i}"), 'queued_at' => now()->subHours($i)])->save();
        }
    };
    $queries = function () use ($user): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $entries = feed($this->actingAs($user)->get(route('activity.index')));
        expect($entries)->not->toBe([]);

        return collect(DB::getQueryLog())->filter(static fn (array $q): bool => preg_match('/from "(environments|projects)" where "\w+"\."id" in/', $q['query']) === 1)->count();
    };

    $deploy(1);
    $few = $queries();
    $deploy(6);

    expect($queries())->toBeLessThanOrEqual($few);
});
