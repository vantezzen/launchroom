<?php

declare(strict_types=1);

use App\Actions\SitePreviews\FallBackSitePreview;
use App\Actions\SitePreviews\PruneSitePreviews;
use App\Actions\SitePreviews\RecordSitePreview;
use App\Actions\SitePreviews\StartSitePreview;
use App\Contracts\DnsResolver;
use App\Data\Domains\EnvironmentProtectionData;
use App\Data\Protocol\V1\ScreenshotResult;
use App\Data\Protocol\V1\TaskResult;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\DomainKind;
use App\Enums\SitePreviewSource;
use App\Enums\TeamRole;
use App\Events\DeploymentStatusChanged;
use App\Jobs\SitePreviews\CaptureSitePreviewJob;
use App\Jobs\SitePreviews\SitePreviewFallbackJob;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\SitePreview;
use App\Models\Team;
use App\Queries\DeploymentSummaries;
use App\Queries\ProjectSummaries;
use App\Services\SitePreviews\SitePreviewStore;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| Site previews (D166, docs/08 §13, docs/09 R63): a `screenshot` task a
| minute after a deployment goes live, the og:image / icon fallback through
| SafeHttpClient, private storage behind `view` on the deployment, the
| instance switch and pruning.
*/

const PREVIEW_WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';

function previewDns(): void
{
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return str_ends_with($hostname, 'example.com') ? ['93.184.216.34'] : [];
        }
    });
}

function liveWeb(DeploymentUi $world): Deployment
{
    $deployment = $world->latest($world->web);
    expect($deployment->status)->toBe(DeploymentStatus::Active);

    return $deployment;
}

function finishCapture(DaemonTask $task, ?ScreenshotResult $result, DaemonTaskStatus $status = DaemonTaskStatus::Succeeded): void
{
    $task->forceFill(['status' => $status, 'result' => $result instanceof ScreenshotResult ? new TaskResult(screenshot: $result) : null, 'finished_at' => now()])->save();
    resolve(RecordSitePreview::class)->handle($task->refresh());
}

function captured(?string $finalUrl = 'https://shop.example.com/'): ScreenshotResult
{
    return new ScreenshotResult(outcome: 'captured', capturedAt: now()->toIso8601ZuluString(), durationMs: 4200, image: PREVIEW_WEBP, width: 1, height: 1, finalUrl: $finalUrl, title: 'Shop <b>fresh</b>');
}

beforeEach(function (): void {
    Projects::useTestKek();
    Storage::fake(SitePreviewStore::DISK);
    Http::preventStrayRequests();
    previewDns();
    // Deploying here would start a preview of the generated domain already.
    InstanceSettings::current()->forceFill(['site_previews' => false])->save();
    $this->world = DeploymentUi::make();
    InstanceSettings::current()->forceFill(['site_previews' => true])->save();
    $this->world->server->forceFill(['daemon_features' => [...($this->world->server->daemon_features ?? []), DaemonFeature::Screenshot->value]])->save();
    $instance = $this->world->web->instances()->sole();
    $this->domain = Domain::query()->create(['team_id' => $this->world->team->id, 'service_instance_id' => $instance->id, 'hostname' => 'shop.example.com', 'kind' => DomainKind::Custom]);
});

test('going live schedules the capture a minute later, unless site previews are off', function (): void {
    Bus::fake([CaptureSitePreviewJob::class]);
    $deployment = liveWeb($this->world);

    event(new DeploymentStatusChanged($deployment->id, DeploymentStatus::Routing, DeploymentStatus::Active));
    Bus::assertDispatched(CaptureSitePreviewJob::class, static fn (CaptureSitePreviewJob $job): bool => $job->deploymentId === $deployment->id && $job->delay !== null);

    InstanceSettings::current()->forceFill(['site_previews' => false])->save();
    Bus::fake([CaptureSitePreviewJob::class]);
    event(new DeploymentStatusChanged($deployment->id, DeploymentStatus::Routing, DeploymentStatus::Active));
    Bus::assertNotDispatched(CaptureSitePreviewJob::class);
});

test('the capture is a pinned screenshot task of the custom domain with the pinned browser', function (): void {
    $preview = resolve(StartSitePreview::class)->handle(liveWeb($this->world));

    $task = DaemonTask::query()->findOrFail($preview?->capture_task_id);
    expect($task->type)->toBe(DaemonTaskType::Screenshot)
        ->and($task->server_id)->toBe($this->world->server->id)
        ->and($task->pinned_to_server)->toBeTrue()
        ->and($task->max_attempts)->toBe(1)
        ->and($task->required_features)->toBe([DaemonFeature::Screenshot->value])
        ->and($task->spec->url)->toBe('https://shop.example.com/')
        ->and($task->spec->image)->toBe(config()->string('launchroom.daemon.system_images.browser'))
        ->and((array) $task->spec->viewport)->toEqual(['width' => 1440, 'height' => 900, 'scale' => 2]);

    // Once per deployment.
    expect(resolve(StartSitePreview::class)->handle(liveWeb($this->world)))->toBeNull()
        ->and(DaemonTask::query()->where('type', DaemonTaskType::Screenshot->value)->count())->toBe(1);
});

test('without a server that takes screenshots the fallback runs at once', function (): void {
    Bus::fake([SitePreviewFallbackJob::class]);
    $this->world->server->forceFill(['daemon_features' => []])->save();

    $preview = resolve(StartSitePreview::class)->handle(liveWeb($this->world));

    expect($preview?->skip_reason)->toBe('no_server')
        ->and($preview?->capture_task_id)->toBeNull();
    Bus::assertDispatched(SitePreviewFallbackJob::class);
});

test('protected environments and allow-listed domains are never fetched', function (string $case): void {
    Bus::fake([SitePreviewFallbackJob::class]);

    if ($case === 'protection') {
        $this->world->production->forceFill(['protection' => new EnvironmentProtectionData(enabled: true)])->save();
    } else {
        $this->domain->forceFill(['allow_from' => ['198.51.100.0/24']])->save();
    }

    $preview = resolve(StartSitePreview::class)->handle(liveWeb($this->world));

    expect($preview?->skip_reason)->toBe('protected')
        ->and($preview?->isFinished())->toBeTrue()
        ->and(DaemonTask::query()->where('type', DaemonTaskType::Screenshot->value)->exists())->toBeFalse();
    Bus::assertNotDispatched(SitePreviewFallbackJob::class);
})->with(['protection', 'allow-list']);

test('a capture is rebuilt, stored privately and served to members only', function (): void {
    $deployment = liveWeb($this->world);
    $preview = resolve(StartSitePreview::class)->handle($deployment);
    finishCapture(DaemonTask::query()->findOrFail($preview?->capture_task_id), captured());

    $preview = $preview?->refresh();
    expect($preview?->source)->toBe(SitePreviewSource::Capture)
        ->and($preview?->title)->toBe('Shop <b>fresh</b>')
        ->and($preview?->image_path)->toBe("site-previews/{$deployment->public_id}/{$preview?->image_version}.webp");

    $row = resolve(DeploymentSummaries::class)->one(DeploymentSummaries::withRelations(Deployment::query()->whereKey($deployment->id))->firstOrFail());
    $url = (string) $row->preview?->imageUrl;
    expect($row->preview?->pending)->toBeFalse()
        ->and($url)->toContain("/d/{$deployment->public_id}/preview/image?v=");

    $this->actingAs($this->world->member(TeamRole::Viewer))->get($url)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, private');

    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $this->actingAs($stranger)->get($url)->assertNotFound();
});

test('captures that failed, were skipped or ended on this dashboard go to the fallback', function (?ScreenshotResult $result, string $reason): void {
    Bus::fake([SitePreviewFallbackJob::class]);
    $preview = resolve(StartSitePreview::class)->handle(liveWeb($this->world));

    finishCapture(DaemonTask::query()->findOrFail($preview?->capture_task_id), $result, $result instanceof ScreenshotResult ? DaemonTaskStatus::Succeeded : DaemonTaskStatus::Failed);

    expect($preview?->refresh()->skip_reason)->toBe($reason)
        ->and($preview?->image_path)->toBeNull();
    Bus::assertDispatched(SitePreviewFallbackJob::class);
})->with([
    'skipped' => [fn (): ScreenshotResult => new ScreenshotResult(outcome: 'skipped', capturedAt: now()->toIso8601ZuluString(), durationMs: 3, reason: 'small'), 'small'],
    'task failed' => [null, 'task'],
    'sign-in page' => [fn (): ScreenshotResult => captured('http://'.parse_url(config()->string('app.url'), PHP_URL_HOST).'/login'), 'browser'],
]);

test('the fallback takes the og:image without its metadata, else the icon and title', function (): void {
    $preview = SitePreview::query()->create(['deployment_id' => liveWeb($this->world)->id, 'team_id' => $this->world->team->id, 'host' => 'shop.example.com', 'requested_at' => now()]);
    $jpeg = "\xFF\xD8\xFF\xE1\x00\x0AExifevil\xFF\xDB\x00\x43\x00".str_repeat("\x01", 64)."\xFF\xC0\x00\x0B\x08\x00\x01\x00\x02\x01\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x12\xFF\xD9";
    Http::fake([
        'https://shop.example.com/' => Http::response('<html><head><title>Fresh coffee</title><meta property="og:image" content="/og.jpg"></head></html>', 200, ['Content-Type' => 'text/html']),
        'https://shop.example.com/og.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'text/html']),
        'https://shop.example.com/favicon.ico' => Http::response('', 404),
    ]);

    resolve(FallBackSitePreview::class)->handle($preview->load('deployment'));

    $preview->refresh();
    expect($preview->source)->toBe(SitePreviewSource::OgImage)
        ->and($preview->image_type)->toBe('jpeg')
        ->and($preview->title)->toBe('Fresh coffee')
        ->and(Storage::disk(SitePreviewStore::DISK)->get((string) $preview->image_path))->not->toContain('evil');
});

test('the fallback without a share image keeps the title; without anything the preview is empty', function (bool $title): void {
    $preview = SitePreview::query()->create(['deployment_id' => liveWeb($this->world)->id, 'team_id' => $this->world->team->id, 'host' => 'shop.example.com', 'requested_at' => now()]);
    Http::fake([
        'https://shop.example.com/' => Http::response($title ? '<title>Fresh coffee</title>' : '<p>hi</p>', 200, ['Content-Type' => 'text/html']),
        'https://shop.example.com/favicon.ico' => Http::response('', 404),
    ]);

    resolve(FallBackSitePreview::class)->handle($preview->load('deployment'));

    expect($preview->refresh()->source)->toBe($title ? SitePreviewSource::Icon : null)
        ->and($preview->isFinished())->toBeTrue();
})->with(['title' => true, 'nothing' => false]);

test('project cards carry the preview of the address they show', function (): void {
    $deployment = liveWeb($this->world);
    $preview = resolve(StartSitePreview::class)->handle($deployment);
    finishCapture(DaemonTask::query()->findOrFail($preview?->capture_task_id), captured());

    $card = resolve(ProjectSummaries::class)->for($this->world->team)[0];
    expect($card->preview?->source)->toBe(SitePreviewSource::Capture)
        ->and($card->preview?->host)->toBe('shop.example.com')
        ->and($card->preview?->imageUrl)->toContain($this->world->project->public_id);
});

test('owners switch site previews on and off; it is audited', function (): void {
    $owner = $this->world->member(TeamRole::Owner);
    $owner->forceFill(['is_instance_owner' => true])->save();

    $this->actingAs($this->world->member(TeamRole::Admin))->put('/settings/system/site-previews', ['enabled' => false])->assertForbidden();
    $this->actingAs($owner)->put('/settings/system/site-previews', ['enabled' => false])->assertRedirect();

    expect(InstanceSettings::current()->site_previews)->toBeFalse()
        ->and(AuditEvent::query()->where('action', AuditAction::SitePreviewsChanged->value)->count())->toBe(1)
        ->and(resolve(StartSitePreview::class)->handle(liveWeb($this->world)))->toBeNull();
});

test('pruning keeps the newest three per service and removes orphaned files', function (): void {
    $deployment = liveWeb($this->world);
    $store = resolve(SitePreviewStore::class);
    $ids = [];

    for ($i = 0; $i < 5; $i++) {
        $copy = $deployment->replicate(['public_id']);
        $copy->forceFill(['status' => DeploymentStatus::Superseded])->save();
        SitePreview::query()->create(['deployment_id' => $copy->id, 'team_id' => $copy->team_id, 'host' => 'shop.example.com', 'requested_at' => now()]);
        Storage::disk(SitePreviewStore::DISK)->put("site-previews/{$copy->public_id}/a.webp", 'x');
        $ids[] = $copy->id;
    }

    Storage::disk(SitePreviewStore::DISK)->put('site-previews/dpl_gone/a.webp', 'x');

    expect(resolve(PruneSitePreviews::class)->handle())->toBe(2)
        ->and(SitePreview::query()->orderBy('deployment_id')->pluck('deployment_id')->all())->toBe(array_slice($ids, 2))
        ->and($store->directories())->toHaveCount(3);
});
