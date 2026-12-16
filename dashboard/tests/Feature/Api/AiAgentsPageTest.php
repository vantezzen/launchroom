<?php

declare(strict_types=1);

use App\Actions\Api\CreateApiToken;
use App\Data\Audit\AuditActor;
use App\Enums\ApiAbility;
use App\Enums\ApiTokenClient;
use App\Enums\TeamRole;
use App\Models\ApiToken;
use Inertia\Testing\AssertableInertia;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
 * MCP in the sidebar (docs/16 §7.7, D165): the MCP server's address, the
 * setup steps and the viewer's connected apps. It creates nothing.
 */

beforeEach(fn () => Projects::useTestKek());

test('every member sees the setup with what their role allows', function (TeamRole $role, bool $canRun): void {
    $world = DeploymentUi::make(false);

    $this->actingAs($world->member($role))
        ->get('/mcp-server')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('mcp-server')
            ->where('team.role', $role->value)
            ->where('team.abilities.7.value', 'run')
            ->where('team.abilities.7.available', $canRun)
            ->where('mcpUrl', config()->string('app.url').'/mcp')
            ->where('cliInstall', 'curl -fsSL https://github.com/vantezzen/launchroom/releases/latest/download/cli.sh | sh')
            ->where('apps', []));

    expect(ApiToken::query()->count())->toBe(0);
})->with([
    'owner' => [TeamRole::Owner, true],
    'developer' => [TeamRole::Developer, false],
    'viewer' => [TeamRole::Viewer, false],
]);

test('it lists only your own connected AI apps', function (): void {
    $world = DeploymentUi::make(false);
    $owner = $world->member(TeamRole::Owner);
    $other = $world->member(TeamRole::Owner);
    $create = resolve(CreateApiToken::class);

    $create->handle($owner, $world->team, 'Claude Code', [ApiAbility::Read], 7, ApiTokenClient::Mcp, AuditActor::system());
    $create->handle($owner, $world->team, 'laptop', [ApiAbility::Read], 7, ApiTokenClient::Cli, AuditActor::system());
    $create->handle($other, $world->team, 'Cursor', [ApiAbility::Read], 7, ApiTokenClient::Mcp, AuditActor::system());

    $this->actingAs($owner)->get('/mcp-server')->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->has('apps', 1)
        ->where('apps.0.name', 'Claude Code'));
});

test('guests are sent to sign in', function (): void {
    $this->get('/mcp-server')->assertRedirect('/login');
    $this->get('/settings/tokens')->assertRedirect('/login');
});

test('the old token pages redirect to where their content is now', function (string $old, string $new): void {
    $world = DeploymentUi::make(false);

    $this->actingAs($world->member(TeamRole::Owner))
        ->get($old)
        ->assertStatus(301)
        ->assertRedirect($new);
})->with([
    'API tokens' => ['/settings/api-tokens', '/settings/tokens#you'],
    'Robot tokens' => ['/settings/robot-tokens', '/settings/tokens#ci'],
    'AI agents' => ['/settings/ai-agents', '/mcp-server'],
]);
