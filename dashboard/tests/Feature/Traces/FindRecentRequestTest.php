<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\Team;
use App\Queries\Traces\FindRecentRequest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Projects;
use Tests\Support\Security;

/*
| "Find a recent request" on /trace (docs/23 §6, D125): an address and a
| time give the team's service that answers there, its logs in the window,
| the firewall's entries for the path and a curl command for a fresh ray.
| Team-scoped by construction; input is parsed, never trusted.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    CarbonImmutable::setTestNow('2026-11-19 12:00:00');
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->server = Security::server($this->team);
    $this->project = Projects::create($this->team, 'shop');
    [$this->service, $this->instance] = Security::liveService($this->project, 'web');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function wafEvent(array $fields): void
{
    DB::table('waf_events')->insert([
        'server_id' => test()->server->id, 'route_id' => 'rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9', 'service_instance_id' => test()->instance->id,
        'project_id' => test()->project->id, 'at' => '2026-11-19T11:58:00Z', 'action' => 'blocked', 'method' => 'POST', 'path' => '/checkout',
        'rule_ids' => '[942100]', 'categories' => '["sqli"]', 'targets' => '[]', 'client_network' => '203.0.113.0/24', 'score' => 5,
        'reference' => 'ref-'.bin2hex(random_bytes(4)), ...$fields,
    ]);
}

/**
 * @return array<string, mixed>
 */
function findPage(string $query, ?Authenticatable $user = null): array
{
    $props = [];
    test()->actingAs($user ?? test()->owner)->get('/trace?'.$query)
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$props): void {
            $page->component('trace');
            $props = $page->toArray()['props'];
        });

    return $props;
}

test('an address of the team finds its service, its logs and the firewall entries for the path', function (): void {
    wafEvent(['reference' => 'ref-new', 'at' => '2026-11-19T11:58:00Z']);
    wafEvent(['reference' => 'ref-under', 'path' => '/checkout/:id', 'at' => '2026-11-19T11:50:00Z', 'action' => 'detected']);
    wafEvent(['reference' => 'ref-other-path', 'path' => '/checkouts']);
    wafEvent(['reference' => 'ref-too-old', 'at' => '2026-11-19T10:30:00Z']);

    $find = findPage('url='.rawurlencode('https://Web.Example.com/checkout?coupon=1'))['find'];

    expect($find['host'])->toBe('web.example.com')
        ->and($find['path'])->toBe('/checkout')
        ->and($find['service']['name'])->toBe('web')
        ->and($find['around'])->toBeFalse()
        ->and($find['logsHref'])->toContain('/logs')->toContain('service='.$this->service->public_id)
        ->and(array_column($find['firewall'], 'requestId'))->toBe(['ref-new', 'ref-under'])
        ->and($find['firewall'][1]['action'])->toBe('detected')
        ->and($find['firewall'][0]['logsHref'])->toContain('q=ref-new')
        ->and($find['command'])->toBe("curl -sI 'https://web.example.com/checkout'");
});

test('a time searches five minutes on each side of it', function (): void {
    wafEvent(['reference' => 'ref-in', 'at' => '2026-11-19T09:03:00Z']);
    wafEvent(['reference' => 'ref-out', 'at' => '2026-11-19T09:20:00Z']);

    $find = findPage('url=web.example.com/checkout&at='.rawurlencode('2026-11-19T09:00:00Z'))['find'];

    expect($find['around'])->toBeTrue()
        ->and($find['from'])->toBe('2026-11-19T08:55:00+00:00')
        ->and($find['to'])->toBe('2026-11-19T09:05:00+00:00')
        ->and(array_column($find['firewall'], 'requestId'))->toBe(['ref-in']);
});

test('ids in the typed path match the firewall\'s normalised paths', function (): void {
    wafEvent(['reference' => 'ref-id', 'path' => '/orders/:id']);

    expect(array_column(findPage('url=web.example.com/orders/12345')['find']['firewall'], 'requestId'))->toBe(['ref-id']);
});

test('another team\'s address finds nothing, and its firewall entries never show', function (): void {
    $other = Team::factory()->create();
    Security::server($other);
    $otherProject = Projects::create($other, 'theirs');
    Security::liveService($otherProject, 'api');

    $find = findPage('url=api.example.com/')['find'];

    expect($find['service'])->toBeNull()
        ->and($find['logsHref'])->toBeNull()
        ->and($find['firewall'])->toBe([]);
});

test('anything that is not an address gets one answer and no lookup', function (string $url): void {
    $props = findPage('url='.rawurlencode($url));

    expect($props['find'])->toBeNull()
        ->and($props['findInput']['url'])->toBe(trim($url));
})->with([
    'no host' => ['/checkout'],
    'spaces in host' => ['not a host/x'],
    'single label' => ['localhost/x'],
]);

test('the command never carries characters that could break out of its quotes', function (): void {
    [, , $raw] = FindRecentRequest::parse("web.example.com/a'b\"c d`e") ?? [null, null, ''];

    expect($raw)->toBe('/abcde');
});

test('a viewer can search too', function (): void {
    expect(findPage('url=web.example.com', memberOf($this->team, TeamRole::Viewer))['find']['service']['name'])->toBe('web');
});
