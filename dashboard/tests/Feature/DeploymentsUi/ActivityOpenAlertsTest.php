<?php

declare(strict_types=1);

use App\Actions\Alerts\DetachAlerts;
use App\Enums\Alerts\AlertRule;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\Team;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| Activity (U41, D125): the alerts still firing pinned above the feed,
| alerts closed by a deletion folded into one row, kind icons (`topic`) and
| "Load older" paging.
*/

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function activityAlert(Team $team, AlertRule $rule, string $title, array $attributes = []): Alert
{
    $alert = new Alert;

    // status and resolved_at change only through transitions in the app; tests set them.
    return tap($alert->forceFill([
        'team_id' => $team->id, 'rule' => $rule, 'subject_key' => $rule->value.':'.str()->random(8),
        'severity' => 'warning', 'title' => $title, 'summary' => "Summary of {$title}",
        'opened_at' => now(), 'last_seen_at' => now(), ...$attributes,
    ]))->save();
}

test('open alerts are pinned with an exact count, critical first, updates left out', function (): void {
    $world = DeploymentUi::make();
    $viewer = $world->member(TeamRole::Viewer);

    activityAlert($world->team, AlertRule::DiskFull, 'Disk on server-1 is 91% full', ['opened_at' => now()->subMinutes(5)]);
    activityAlert($world->team, AlertRule::BackupFailed, 'Backup of postgres failed', ['severity' => 'critical', 'opened_at' => now()->subHour(), 'project_id' => $world->project->id]);
    activityAlert($world->team, AlertRule::UpdateAvailable, 'listmonk v6.3.0 is out');
    activityAlert($world->team, AlertRule::CpuHigh, 'CPU on server-1 stays high', ['status' => 'resolved', 'resolved_at' => now()]);

    $this->actingAs($viewer)->get(route('activity.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('activity')
            ->where('openAlerts.total', 2)
            ->has('openAlerts.entries', 2)
            ->where('openAlerts.entries.0.title', 'Backup of postgres failed')
            ->where('openAlerts.entries.0.topic', 'backup')
            ->where('openAlerts.entries.1.topic', 'disk')
            ->where('hasMore', false)
            ->where('filters.limit', 50));

    // The project page pins the project's alerts only, and its Alerts filter works.
    $this->actingAs($viewer)->get(route('projects.activity', $world->project->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('openAlerts.total', 1));
    $this->actingAs($viewer)->get(route('projects.activity', [$world->project->public_id, 'kind' => 'alerts', 'state' => 'open']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('entries', 1)->where('entries.0.title', 'Backup of postgres failed'));
});

test('open alerts stay in their team', function (): void {
    $world = DeploymentUi::make();
    $outside = DeploymentUi::make();
    activityAlert($outside->team, AlertRule::DiskFull, 'Disk of another team');

    $this->actingAs($world->member(TeamRole::Viewer))->get(route('activity.index'))
        ->assertInertia(fn ($page) => $page->where('openAlerts.total', 0)->has('openAlerts.entries', 0)
            ->where('entries', fn ($entries): bool => collect($entries)->doesntContain('title', 'Disk of another team')));
});

test('alerts closed by deleting their project fold into one row at the deletion', function (): void {
    $world = DeploymentUi::make();
    foreach (['web is unhealthy', 'Backup of postgres failed', 'Requests to web fail'] as $title) {
        activityAlert($world->team, AlertRule::ServiceUnhealthy, $title, ['project_id' => $world->project->id, 'opened_at' => now()->subDays(2)]);
    }

    resolve(DetachAlerts::class)->handle('The project was deleted.', $world->project->id);

    $this->actingAs($world->member(TeamRole::Viewer))->get(route('activity.index', ['kind' => 'alerts']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('entries', 1)
            ->where('entries.0.title', 'Closed 3 alerts: the project was deleted')
            ->where('entries.0.topic', 'closed')
            ->where('entries.0.status', 'resolved')
            ->where('entries.0.href', null)
            ->where('entries.0.at', fn (string $at): bool => now()->diffInMinutes($at, true) < 2)
            ->where('openAlerts.total', 0));
});

test('load older grows the page by 50 and says when there is more', function (): void {
    $world = DeploymentUi::make();
    $viewer = $world->member(TeamRole::Viewer);

    foreach (range(1, 60) as $i) {
        activityAlert($world->team, AlertRule::CpuHigh, "CPU alert {$i}", ['status' => 'resolved', 'resolved_at' => now()->subMinutes($i), 'opened_at' => now()->subMinutes($i + 1)]);
    }

    $this->actingAs($viewer)->get(route('activity.index', ['kind' => 'alerts']))
        ->assertInertia(fn ($page) => $page->has('entries', 50)->where('hasMore', true));

    $this->actingAs($viewer)->get(route('activity.index', ['kind' => 'alerts', 'limit' => 100]))
        ->assertInertia(fn ($page) => $page->has('entries', 60)->where('hasMore', false)->where('filters.limit', 100));

    $this->actingAs($viewer)->get(route('activity.index', ['limit' => 5000]))->assertSessionHasErrors('limit');
});

test('security alerts of one scan read as N security updates', function (): void {
    $world = DeploymentUi::make();
    foreach (['lodash', 'next', 'node'] as $package) {
        activityAlert($world->team, AlertRule::Vulnerability, "{$package} needs an update", ['facts' => ['Package' => "{$package} 1.0.0"]]);
    }

    $this->actingAs($world->member(TeamRole::Viewer))->get(route('activity.index'))
        ->assertInertia(fn ($page) => $page
            ->where('openAlerts.total', 3)
            ->has('openAlerts.entries', 1)
            ->where('openAlerts.entries.0.title', fn (string $title): bool => str_starts_with($title, '3 security updates: '))
            ->where('openAlerts.entries.0.topic', 'security'));
});
