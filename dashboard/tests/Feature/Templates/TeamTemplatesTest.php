<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Enums\TeamRole;
use App\Enums\Templates\TeamTemplateSource;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use App\Models\Variable;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TemplateFetcher;
use App\Services\Variables\VariableStore;
use Database\Factories\TeamTemplateFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Projects;

/*
| A team's own templates (D136, docs/17 §3.6): added by upload, paste or an
| https URL (through SafeHttpClient), checked by the same strict compiler,
| scoped to the team, used like launchroom's templates and updated from
| their URL only after the change was shown.
*/

const RAW_URL = 'https://raw.githubusercontent.com/example/templates/main/whoami.yaml';

beforeEach(function (): void {
    Projects::useTestKek();
    Queue::fake();
    Http::preventStrayRequests();
    config(['inertia.ssr.enabled' => false]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return match ($hostname) {
                'raw.githubusercontent.com', 'gist.githubusercontent.com', 'example.com' => ['185.199.108.133'],
                'intranet.example.com' => ['10.0.0.5'],
                default => [],
            };
        }
    });
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
});

dataset('roles', [
    'owner' => [TeamRole::Owner],
    'admin' => [TeamRole::Admin],
    'developer' => [TeamRole::Developer],
    'viewer' => [TeamRole::Viewer],
]);

test('policy matrix: owners and admins manage the shelf, members see it, other teams nothing', function (TeamRole $role): void {
    $user = memberOf($this->team, $role);
    $mine = TeamTemplate::factory()->create(['team_id' => $this->team->id]);
    $other = TeamTemplate::factory()->create();
    $gate = Gate::forUser($user);
    $manage = in_array($role, [TeamRole::Owner, TeamRole::Admin], true);

    expect([
        'viewAny' => $gate->allows('viewAny', [TeamTemplate::class, $this->team]),
        'view' => $gate->allows('view', $mine),
        'create' => $gate->allows('create', [TeamTemplate::class, $this->team]),
        'update' => $gate->allows('update', $mine),
        'delete' => $gate->allows('delete', $mine),
        'other.view' => $gate->allows('view', $other),
        'other.create' => $gate->allows('create', [TeamTemplate::class, $other->team]),
        'other.update' => $gate->allows('update', $other),
        'other.delete' => $gate->allows('delete', $other),
    ])->toBe([
        'viewAny' => true,
        'view' => true,
        'create' => $manage,
        'update' => $manage,
        'delete' => $manage,
        'other.view' => false,
        'other.create' => false,
        'other.update' => false,
        'other.delete' => false,
    ]);
})->with('roles');

test('the live check shows the template, its images and every problem with its line', function (): void {
    $this->actingAs($this->developer)->postJson(route('team-templates.check'), ['source' => 'paste', 'content' => TeamTemplateFactory::WHOAMI])->assertForbidden();

    $this->actingAs($this->admin)->postJson(route('team-templates.check'), ['source' => 'paste', 'content' => TeamTemplateFactory::WHOAMI])
        ->assertOk()
        ->assertJsonPath('slug', 'whoami')
        ->assertJsonPath('template.name', 'Whoami')
        ->assertJsonPath('template.preview.services.0.key', 'whoami')
        ->assertJsonPath('images.0.image', 'docker.io/traefik/whoami:v1.11.0')
        ->assertJsonPath('images.0.pinned', false)
        ->assertJsonPath('notes.0.kind', 'warning')
        ->assertJsonPath('replaces', null);

    $privileged = str_replace('    ports: ["8080"]', "    ports: [\"8080\"]\n    privileged: true", TeamTemplateFactory::WHOAMI);
    $this->actingAs($this->admin)->postJson(route('team-templates.check'), ['source' => 'upload', 'content' => $privileged])
        ->assertOk()
        ->assertJsonPath('template', null)
        ->assertJsonFragment(['kind' => 'refused', 'line' => 13]);

    expect(TeamTemplate::query()->count())->toBe(0);
});

test('a template by paste or upload is saved to the team, audited, and replaces one with the same id', function (): void {
    $this->actingAs($this->developer)->post(route('team-templates.store'), ['source' => 'paste', 'content' => TeamTemplateFactory::WHOAMI])->assertForbidden();

    $this->actingAs($this->owner)->post(route('team-templates.store'), ['source' => 'upload', 'content' => TeamTemplateFactory::WHOAMI])
        ->assertRedirect()->assertSessionHasNoErrors();

    $template = TeamTemplate::query()->sole();
    expect($template->team_id)->toBe($this->team->id)
        ->and($template->slug)->toBe('whoami')
        ->and($template->source)->toBe(TeamTemplateSource::Upload)
        ->and($template->content_sha256)->toBe(hash('sha256', TeamTemplateFactory::WHOAMI))
        ->and(AuditEvent::query()->where('action', 'template.added')->sole()->meta)->toMatchArray(['template' => 'whoami', 'source' => 'upload'])
        ->and((string) json_encode(AuditEvent::query()->where('action', 'template.added')->sole()->meta))->not->toContain('traefik');

    $this->actingAs($this->admin)->postJson(route('team-templates.check'), ['source' => 'paste', 'content' => TeamTemplateFactory::WHOAMI])
        ->assertJsonPath('replaces', 'Whoami');

    $renamed = str_replace('name: Whoami', 'name: Who am I', TeamTemplateFactory::WHOAMI);
    $this->actingAs($this->admin)->post(route('team-templates.store'), ['source' => 'paste', 'content' => $renamed])->assertSessionHasNoErrors();

    expect(TeamTemplate::query()->sole()->name)->toBe('Who am I')
        ->and(AuditEvent::query()->where('action', 'template.replaced')->count())->toBe(1);
});

test('refused files, built-in ids and the per-team limit are never saved', function (): void {
    $this->actingAs($this->owner)->post(route('team-templates.store'), [
        'source' => 'paste',
        'content' => str_replace('    ports: ["8080"]', "    ports: [\"8080\"]\n    volumes: [\"/var/run/docker.sock:/var/run/docker.sock\"]", TeamTemplateFactory::WHOAMI),
    ])->assertSessionHasErrors('content');

    $this->actingAs($this->owner)->post(route('team-templates.store'), [
        'source' => 'paste',
        'content' => str_replace('id: whoami', 'id: umami', TeamTemplateFactory::WHOAMI),
    ])->assertSessionHasErrors('content');
    expect(session('errors')->first('content'))->toContain('umami');

    $this->actingAs($this->owner)->post(route('team-templates.store'), ['source' => 'paste', 'content' => str_repeat('#', TeamTemplate::MAX_BYTES + 1)])
        ->assertSessionHasErrors('content');

    foreach (range(1, TeamTemplate::MAX_PER_TEAM) as $index) {
        TeamTemplate::factory()->create(['team_id' => $this->team->id, 'slug' => "t-{$index}"]);
    }

    $this->actingAs($this->owner)->post(route('team-templates.store'), ['source' => 'paste', 'content' => TeamTemplateFactory::WHOAMI])
        ->assertSessionHasErrors('content');
    expect(session('errors')->first('content'))->toContain('Remove one first');
    expect(TeamTemplate::query()->where('team_id', $this->team->id)->count())->toBe(TeamTemplate::MAX_PER_TEAM);
});

test('a URL template is read through SafeHttpClient, GitHub file pages from their raw address', function (): void {
    Http::fake([RAW_URL => Http::response(TeamTemplateFactory::WHOAMI, 200, ['Content-Type' => 'text/plain'])]);

    $this->actingAs($this->owner)->postJson(route('team-templates.check'), ['source' => 'url', 'url' => 'github.com/example/templates/blob/main/whoami.yaml'])
        ->assertOk()
        ->assertJsonPath('url', RAW_URL)
        ->assertJsonPath('template.id', 'whoami');

    $this->actingAs($this->owner)->post(route('team-templates.store'), ['source' => 'url', 'url' => RAW_URL])->assertSessionHasNoErrors();

    $template = TeamTemplate::query()->sole();
    expect($template->source)->toBe(TeamTemplateSource::Url)
        ->and($template->source_url)->toBe(RAW_URL)
        ->and($template->fetched_at)->not->toBeNull();

    Http::assertSent(fn (Request $request): bool => $request->url() === RAW_URL && $request->method() === 'GET');
});

test('URL fetches refuse private addresses, other hosts behind redirects, web pages and large files', function (string $url, mixed $response, string $words): void {
    Http::fake(['*' => $response]);

    $this->actingAs($this->owner)->postJson(route('team-templates.check'), ['source' => 'url', 'url' => $url])
        ->assertOk()
        ->assertJsonPath('template', null)
        ->assertJsonPath('error', fn (string $error): bool => str_contains($error, $words));
})->with([
    'a private address' => ['https://intranet.example.com/t.yaml', fn () => Http::response(TeamTemplateFactory::WHOAMI), 'public https'],
    'plain http' => ['http://example.com/t.yaml', fn () => Http::response(TeamTemplateFactory::WHOAMI), 'https address'],
    'credentials in the URL' => ['https://user:pass@example.com/t.yaml', fn () => Http::response(TeamTemplateFactory::WHOAMI), 'https address'],
    'a redirect to another host' => [RAW_URL, fn () => Http::response('', 302, ['Location' => 'https://evil.example.net/t.yaml']), 'forwards to evil.example.net'],
    'a web page' => [RAW_URL, fn () => Http::response('<!DOCTYPE html><html></html>'), 'web page'],
    'a missing file' => [RAW_URL, fn () => Http::response('Not found', 404), '404'],
    'a file over the cap' => [RAW_URL, fn () => Http::response(str_repeat('#', TeamTemplate::MAX_BYTES + 10)), 'larger than'],
]);

test('a redirect within the same host is followed', function (): void {
    Http::fake([
        'https://example.com/old.yaml' => Http::response('', 301, ['Location' => '/new.yaml']),
        'https://example.com/new.yaml' => Http::response(TeamTemplateFactory::WHOAMI),
    ]);

    $result = resolve(TemplateFetcher::class)->fetch('https://example.com/old.yaml');

    expect($result['content'])->toBe(TeamTemplateFactory::WHOAMI);
});

test('the gallery and the canvas catalog list the team’s templates after launchroom’s, for this team only', function (): void {
    $mine = TeamTemplate::factory()->create(['team_id' => $this->team->id]);
    TeamTemplate::factory()->create(['slug' => 'elsewhere', 'name' => 'Elsewhere']);
    $builtIns = count(resolve(TemplateCatalog::class)->summaries());

    $this->actingAs($this->developer)->get(route('projects.templates'))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('templates', $builtIns + 1)
            ->where('templates.0.teamTemplate', null)
            ->where("templates.{$builtIns}.id", 'whoami')
            ->where("templates.{$builtIns}.teamTemplate.publicId", $mine->public_id)
            ->where("templates.{$builtIns}.teamTemplate.images.0.image", 'docker.io/traefik/whoami:v1.11.0')
            ->where('canManageTemplates', false));

    $this->actingAs($this->admin)->get(route('projects.templates'))
        ->assertInertia(fn ($page) => $page->where('canManageTemplates', true));

    $project = Projects::create($this->team);
    $this->actingAs($this->developer)->getJson(route('projects.catalog', [$project, $project->production()->sole()]))
        ->assertOk()
        ->assertJsonCount($builtIns + 1, 'templates')
        ->assertJsonPath("templates.{$builtIns}.teamTemplate.publicId", $mine->public_id);
});

test('a project from a team template is created like one from a built-in, and deploys', function (): void {
    Projects::server($this->team);
    $template = TeamTemplate::factory()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->viewer)->post(route('projects.team-templates.store', $template), ['name' => 'Probe'])->assertForbidden();

    $this->actingAs($this->developer)->post(route('projects.team-templates.store', $template), ['name' => 'Probe'])->assertRedirect();

    $project = Project::query()->where('name', 'Probe')->sole();
    $service = Service::query()->where('project_id', $project->id)->sole();

    expect($service->slug)->toBe('whoami')
        ->and($service->icon)->toBe('docker')
        ->and(Deployment::query()->count())->toBeGreaterThan(0)
        ->and(AuditEvent::query()->where('action', 'project.imported')->sole()->meta)
        ->toMatchArray(['source' => 'template', 'template' => 'whoami', 'teamTemplate' => $template->public_id]);

    // Another team's template doesn't resolve, even for someone in both teams.
    $other = TeamTemplate::factory()->create(['slug' => 'other']);
    $this->actingAs($this->developer)->post(route('projects.team-templates.store', $other), ['name' => 'Nope'])->assertNotFound();
    $both = memberOf($this->team, TeamRole::Developer);
    Membership::query()->create(['team_id' => $other->team_id, 'user_id' => $both->id, 'role' => TeamRole::Developer]);
    $this->actingAs($both)->post(route('projects.team-templates.store', $other), ['name' => 'Nope'])->assertNotFound();
});

test('a team template is added to a canvas staged, and a broken stored file is refused', function (): void {
    $project = Projects::create($this->team);
    $environment = $project->production()->sole();
    $template = TeamTemplate::factory()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->developer)->post(route('projects.catalog.team.store', [$project, $environment, $template]))
        ->assertRedirect(route('projects.canvas', [$project, $environment]));

    expect(Service::query()->where('project_id', $project->id)->pluck('slug')->all())->toContain('whoami')
        ->and(Deployment::query()->count())->toBe(0);

    $broken = TeamTemplate::factory()->create(['team_id' => $this->team->id, 'slug' => 'broken', 'content' => str_replace('    ports: ["8080"]', "    ports: [\"8080\"]\n    privileged: true", TeamTemplateFactory::WHOAMI)]);
    $this->actingAs($this->developer)->post(route('projects.catalog.team.store', [$project, $environment, $broken]))->assertRedirect();
    expect(Service::query()->where('project_id', $project->id)->count())->toBe(1);

    $this->actingAs($this->developer)->get(route('projects.templates'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('templates', fn ($templates): bool => collect($templates)->contains(
            fn (array $summary): bool => ($summary['teamTemplate']['publicId'] ?? null) === $broken->public_id && $summary['teamTemplate']['problems'] !== [],
        )));
});

test('check for updates shows the diff, applies only the version shown, and keeps the id', function (): void {
    $template = TeamTemplate::factory()->fromUrl(RAW_URL)->create(['team_id' => $this->team->id, 'fetched_at' => now()->subDay()]);
    $newer = str_replace(['whoami:v1.11.0', '    ports: ["8080"]'], ['whoami:v1.12.0', "    ports: [\"8080\"]\n    environment:\n      WHOAMI_NAME: probe"], TeamTemplateFactory::WHOAMI);

    Http::fake([RAW_URL => Http::sequence()->push(TeamTemplateFactory::WHOAMI)->push($newer)->push($newer)->push($newer.'# again')]);

    $this->actingAs($this->developer)->postJson(route('team-templates.check-update', $template))->assertForbidden();

    // Unchanged: nothing to apply, only "fetched" moves.
    $this->actingAs($this->admin)->postJson(route('team-templates.check-update', $template))->assertOk()->assertJsonPath('changed', false);
    expect($template->refresh()->fetched_at->isToday())->toBeTrue();

    $response = $this->actingAs($this->admin)->postJson(route('team-templates.check-update', $template))
        ->assertOk()
        ->assertJsonPath('changed', true)
        ->assertJsonPath('check.template.id', 'whoami');
    $changes = collect($response->json('changes'))->map(fn (array $change): string => $change['subject'].' '.($change['detail'] ?? ''))->implode("\n");
    expect($changes)->toContain('Image of whoami docker.io/traefik/whoami:v1.11.0 → docker.io/traefik/whoami:v1.12.0')
        ->toContain('Variable WHOAMI_NAME of whoami');
    expect($template->refresh()->content)->toBe(TeamTemplateFactory::WHOAMI);

    $this->actingAs($this->admin)->put(route('team-templates.update', $template), ['sha256' => $response->json('sha256')])->assertSessionHasNoErrors();
    expect($template->refresh()->content)->toBe($newer)
        ->and(AuditEvent::query()->where('action', 'template.updated')->sole()->meta)->toMatchArray(['template' => 'whoami', 'sha256' => hash('sha256', $newer)]);

    // The file changed again since it was shown: nothing is applied.
    $this->actingAs($this->admin)->put(route('team-templates.update', $template), ['sha256' => hash('sha256', $newer)])->assertSessionHasErrors('template');
    expect($template->refresh()->content)->toBe($newer);
});

test('templates of other teams are out of reach and removing one is audited', function (): void {
    $other = TeamTemplate::factory()->create(['slug' => 'other']);
    $mine = TeamTemplate::factory()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->owner)->delete(route('team-templates.destroy', $other))->assertNotFound();
    $this->actingAs($this->owner)->postJson(route('team-templates.check-update', $other))->assertNotFound();
    $this->actingAs($this->developer)->delete(route('team-templates.destroy', $mine))->assertForbidden();

    $this->actingAs($this->admin)->delete(route('team-templates.destroy', $mine))->assertRedirect();

    expect(TeamTemplate::query()->whereKey($mine->id)->exists())->toBeFalse()
        ->and(TeamTemplate::query()->whereKey($other->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'template.removed')->sole()->meta)->toMatchArray(['template' => 'whoami']);
});

test('generated values in a team template never reach the response or the audit log', function (): void {
    Projects::server($this->team);
    $yaml = str_replace('    ports: ["8080"]', "    ports: [\"8080\"]\n    environment:\n      APP_SECRET: \${generate:password:40}", TeamTemplateFactory::WHOAMI);
    $template = TeamTemplate::factory()->create(['team_id' => $this->team->id, 'content' => $yaml, 'content_sha256' => hash('sha256', $yaml)]);

    $response = $this->actingAs($this->developer)->post(route('projects.team-templates.store', $template), ['name' => 'Secretive']);
    $project = Project::query()->where('name', 'Secretive')->sole();
    $secret = Variable::query()->where('project_id', $project->id)->where('key', 'APP_SECRET')->sole();
    $value = resolve(VariableStore::class)->plaintext($project, $secret);

    expect($value)->toMatch('/^[A-Za-z0-9]{40}$/')
        ->and((string) $response->getContent())->not->toContain($value)
        ->and(AuditEvent::query()->get()->map(fn (AuditEvent $event): string => (string) json_encode($event->meta))->implode("\n"))->not->toContain($value);
});
