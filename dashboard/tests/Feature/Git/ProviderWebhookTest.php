<?php

declare(strict_types=1);

use App\Enums\Git\GitConnectionStatus;
use App\Enums\Git\GitEventSource;
use App\Enums\Git\GitProviderKind;
use App\Enums\Git\PullRequestAction;
use App\Enums\Git\WebhookDeliveryStatus;
use App\Enums\TeamRole;
use App\Events\Git\GitPushReceived;
use App\Events\Git\PullRequestEventReceived;
use App\Jobs\Git\PollConnectionNowJob;
use App\Models\Git\GitRepository;
use App\Models\Git\WebhookDelivery;
use App\Models\Team;
use App\Services\Git\GitProviders;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GitProviderFake;

/*
| GitLab, Gitea/Forgejo and generic git webhooks (docs/19 §5, docs/09 R17):
| fail closed, dedupe, normalization into the neutral push / pull request events.
*/

const PW_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const PW_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

beforeEach(function (): void {
    GitProviderFake::setUp();
    Event::fake([GitPushReceived::class, PullRequestEventReceived::class]);

    $this->team = Team::factory()->create();
    memberOf($this->team, TeamRole::Owner);
    $this->gitlab = GitProviderFake::connection($this->team, GitProviderKind::GitLab);
    $this->gitea = GitProviderFake::connection($this->team, GitProviderKind::Gitea);

    // GitLab's API is the source of truth for webhook facts (the token
    // covers no body, docs/19 §5): what the branch points at, the merge
    // request as GitLab has it and who added a label.
    $this->glabBranch = PW_B;
    $this->glabMr = glabLiveMergeRequest();
    $this->glabLabelEvents = [];
    Http::fake([
        GitProviderFake::GITLAB.'/api/v4/projects/42/repository/branches/*' => fn () => $this->glabBranch === null ? Http::response(['message' => '404 Branch Not Found'], 404) : Http::response(['name' => 'main', 'commit' => ['id' => $this->glabBranch, 'message' => 'from the API']]),
        GitProviderFake::GITLAB.'/api/v4/projects/42/merge_requests/7' => fn () => $this->glabMr === null ? Http::response([], 500) : Http::response($this->glabMr),
        GitProviderFake::GITLAB.'/api/v4/projects/42/merge_requests/7/resource_label_events*' => fn () => Http::response($this->glabLabelEvents),
    ]);
});

/**
 * The merge request as GitLab's API returns it.
 *
 * @return array<string, mixed>
 */
function glabLiveMergeRequest(array $overrides = []): array
{
    return array_replace([
        'iid' => 7,
        'title' => 'Feature',
        'state' => 'opened',
        'sha' => PW_B,
        'source_project_id' => 42,
        'target_project_id' => 42,
        'source_branch' => 'feature',
        'target_branch' => 'main',
        'draft' => false,
        'labels' => ['ui'],
        'author' => ['id' => 9, 'username' => 'grace'],
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function glabPush(array $overrides = []): array
{
    return array_replace_recursive([
        'object_kind' => 'push',
        'ref' => 'refs/heads/main',
        'before' => PW_A,
        'after' => PW_B,
        'checkout_sha' => PW_B,
        'user_name' => 'Ada Lovelace',
        'user_username' => 'ada',
        'user_avatar' => GitProviderFake::GITLAB.'/uploads/-/system/user/avatar/7/avatar.png',
        'project' => ['id' => 42, 'path_with_namespace' => 'acme/platform/web', 'default_branch' => 'main', 'visibility_level' => 0],
        'commits' => [
            ['id' => PW_B, 'message' => 'Add pricing page', 'author' => ['name' => 'Ada', 'email' => 'ada@example.com'], 'added' => ['pages/pricing.tsx'], 'modified' => ['package.json'], 'removed' => []],
        ],
        'total_commits_count' => 1,
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function glabMergeRequest(string $action = 'open', ?int $sourceProject = 42, array $extra = []): array
{
    return array_replace_recursive([
        'object_kind' => 'merge_request',
        'user' => ['id' => 9, 'username' => 'grace'],
        'project' => ['id' => 42, 'path_with_namespace' => 'acme/platform/web', 'default_branch' => 'main', 'visibility_level' => 0],
        'object_attributes' => [
            'iid' => 7,
            'title' => 'Feature',
            'state' => 'opened',
            'action' => $action,
            'source_project_id' => $sourceProject,
            'target_project_id' => 42,
            'source_branch' => 'feature',
            'target_branch' => 'main',
            'author_id' => 9,
            'last_commit' => ['id' => PW_B],
        ],
        'labels' => [['title' => 'ui']],
    ], $extra);
}

/**
 * @return array<string, mixed>
 */
function fgPush(): array
{
    return [
        'ref' => 'refs/heads/main',
        'before' => PW_A,
        'after' => PW_B,
        'repository' => ['id' => 11, 'full_name' => 'acme/api', 'default_branch' => 'main', 'private' => true],
        'head_commit' => ['id' => PW_B, 'message' => 'Fix login', 'author' => ['name' => 'Ada', 'email' => 'ada@example.com', 'username' => 'ada']],
        'commits' => [['id' => PW_B, 'message' => 'Fix login', 'added' => [], 'modified' => ['api/login.go'], 'removed' => []]],
        'total_commits' => 1,
        'sender' => ['login' => 'ada', 'avatar_url' => 'https://evil.example.net/avatar.png'],
    ];
}

/**
 * @return array<string, mixed>
 */
function fgPullRequest(string $action = 'opened', int $headRepo = 11): array
{
    return [
        'action' => $action,
        'number' => 3,
        'repository' => ['id' => 11, 'full_name' => 'acme/api', 'default_branch' => 'main', 'private' => true],
        'pull_request' => [
            'number' => 3,
            'title' => 'Better login',
            'user' => ['login' => 'grace'],
            'head' => ['ref' => 'login', 'sha' => PW_B, 'repo' => ['id' => $headRepo]],
            'base' => ['ref' => 'main', 'repo' => ['id' => 11]],
            'labels' => [],
            'merged' => false,
        ],
        'sender' => ['login' => 'grace'],
    ];
}

test('a GitLab push with the right token becomes a GitPushReceived of the connection', function (): void {
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush())->assertStatus(202);

    Event::assertDispatched(GitPushReceived::class, fn (GitPushReceived $event): bool => $event->installation->is($this->gitlab)
        && $event->installation->gitProvider() === GitProviderKind::GitLab
        && $event->repositoryId === 42
        && $event->ref === 'refs/heads/main'
        && $event->after === PW_B
        && $event->headCommit->message === 'Add pricing page'
        && $event->headCommit->authorLogin === 'ada'
        && $event->headCommit->authorAvatarUrl === GitProviderFake::GITLAB.'/uploads/-/system/user/avatar/7/avatar.png'
        && $event->changedFiles === ['package.json', 'pages/pricing.tsx']
        && $event->source === GitEventSource::Webhook);

    expect(GitRepository::query()->where('git_connection_id', $this->gitlab->id)->sole())
        ->external_id->toBe(42)
        ->full_name->toBe('acme/platform/web')
        ->and(WebhookDelivery::query()->sole())
        ->git_connection_id->toBe($this->gitlab->id)
        ->status->toBe(WebhookDeliveryStatus::Processed);
});

test('GitLab webhooks fail closed: no token, a wrong token, another connection’s token', function (?string $token): void {
    if ($token === 'other') {
        $token = GitProviderFake::secret(GitProviderFake::connection(Team::factory()->create(), GitProviderKind::GitLab, accountId: 8));
    }

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush(), token: $token)->assertUnauthorized();

    Event::assertNotDispatched(GitPushReceived::class);
    expect(WebhookDelivery::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'wrong' => ['not-the-secret'],
    'other connection' => ['other'],
]);

test('a webhook for a connection that is not active, or of the wrong provider path, is refused', function (): void {
    $pending = GitProviderFake::connection($this->team, GitProviderKind::GitLab, GitConnectionStatus::Pending, accountId: 99);
    GitProviderFake::gitlabWebhook($this, $pending, 'Push Hook', glabPush())->assertUnauthorized();

    // A Gitea connection's id on the GitLab path.
    GitProviderFake::post($this, '/webhooks/gitlab/'.$this->gitea->public_id, json_encode(glabPush(), JSON_THROW_ON_ERROR), [
        'X-Gitlab-Event' => 'Push Hook',
        'X-Gitlab-Event-UUID' => 'b5b4a1a2-0000-4000-8000-000000000001',
        'X-Gitlab-Token' => GitProviderFake::secret($this->gitea),
    ])->assertUnauthorized();

    $this->postJson('/webhooks/gitlab/not-an-id', glabPush(), ['X-Gitlab-Token' => 'x'])->assertUnauthorized();
    Event::assertNotDispatched(GitPushReceived::class);
});

test('a replayed GitLab delivery is processed once', function (): void {
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush(), uuid: 'b5b4a1a2-0000-4000-8000-000000000002')->assertStatus(202);
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush(), uuid: 'b5b4a1a2-0000-4000-8000-000000000002')->assertStatus(202)->assertJson(['status' => 'duplicate']);

    Event::assertDispatchedTimes(GitPushReceived::class, 1);
});

test('a push the webhook already reported, a deleted branch and a skip marker emit nothing', function (): void {
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush());
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush());
    $this->glabBranch = null;
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush(['after' => str_repeat('0', 40)]));
    $this->glabBranch = str_repeat('c', 40);
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush(['after' => str_repeat('c', 40), 'commits' => [['id' => str_repeat('c', 40), 'message' => 'docs [skip ci]']]]));

    Event::assertDispatchedTimes(GitPushReceived::class, 1);
});

test('large GitLab pushes report changed files as unknown', function (): void {
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush(['total_commits_count' => 25]));

    Event::assertDispatched(GitPushReceived::class, fn (GitPushReceived $event): bool => $event->changedFiles === null);
});

test('a GitLab merge request becomes a PullRequestEventReceived with GitLab’s numbers', function (): void {
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('update', extra: ['object_attributes' => ['oldrev' => PW_A]]))->assertStatus(202);

    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->installation->is($this->gitlab)
        && $event->action === PullRequestAction::Synchronize
        && $event->number === 7
        && $event->headSha === PW_B
        && $event->headRef === 'feature'
        && $event->baseRef === 'main'
        && ! $event->isFork
        && $event->authorPermission === null
        && $event->labels === ['ui']);
});

test('GitLab fork merge requests look up the author’s access level; a failed lookup is no write access', function (int $status, array $body, string $expected): void {
    Http::fake([GitProviderFake::GITLAB.'/api/v4/projects/42/members/all/9' => Http::response($body, $status)]);
    $this->glabMr = glabLiveMergeRequest(['source_project_id' => 1234]);

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('open', sourceProject: 1234));

    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->isFork && $event->authorPermission === $expected);
})->with([
    'developer' => [200, ['access_level' => 30], 'write'],
    'reporter' => [200, ['access_level' => 20], 'read'],
    'not a member' => [404, [], 'none'],
    'GitLab down' => [500, [], 'unknown'],
]);

test('a merged GitLab merge request closes; approvals and other actions map', function (): void {
    $this->glabMr = glabLiveMergeRequest(['state' => 'merged']);
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('merge', extra: ['object_attributes' => ['state' => 'merged']]));
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('approved'));

    Event::assertDispatchedTimes(PullRequestEventReceived::class, 1);
    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Closed && $event->merged);
});

test('a forged GitLab push for a commit the branch doesn’t point at emits nothing (SSRF-1)', function (): void {
    // A token holder claims the branch moved to another reachable commit.
    $this->glabBranch = PW_A;

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Push Hook', glabPush())->assertStatus(202);

    Event::assertNotDispatched(GitPushReceived::class);
    expect(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatus::Ignored)
        ->and(GitRepository::query()->where('git_connection_id', $this->gitlab->id)->exists())->toBeFalse();
});

test('a GitLab push is ignored when the API does not confirm it, and a tag is confirmed by its tag object', function (): void {
    Http::fake([
        GitProviderFake::GITLAB.'/api/v4/projects/42/repository/tags/v1' => Http::response(['name' => 'v1', 'target' => PW_B, 'commit' => ['id' => PW_A]]),
        GitProviderFake::GITLAB.'/api/v4/projects/42/repository/tags/v2' => Http::response([], 500),
    ]);

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Tag Push Hook', glabPush(['ref' => 'refs/tags/v2']));
    Event::assertNotDispatched(GitPushReceived::class);

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Tag Push Hook', glabPush(['ref' => 'refs/tags/v1']));
    Event::assertDispatched(GitPushReceived::class, fn (GitPushReceived $event): bool => $event->ref === 'refs/tags/v1' && $event->after === PW_B);
});

test('GitLab merge request facts come from the API, not the payload (SSRF-1)', function (): void {
    // The payload claims a same-project merge request with another head;
    // GitLab says it comes from a fork, with the fork's head.
    Http::fake([GitProviderFake::GITLAB.'/api/v4/projects/42/members/all/9' => Http::response([], 404)]);
    $this->glabMr = glabLiveMergeRequest(['source_project_id' => 1234, 'sha' => PW_A, 'title' => 'Real title']);

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('open', sourceProject: 42, extra: ['object_attributes' => ['title' => '[x](https://evil.example)']]));

    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->isFork
        && $event->headSha === PW_A
        && $event->title === 'Real title'
        && $event->authorPermission === 'none');
});

test('a GitLab merge request event is ignored when the API does not answer or disagrees about its state', function (?array $live, string $action): void {
    $this->glabMr = $live;

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest($action));

    Event::assertNotDispatched(PullRequestEventReceived::class);
})->with([
    'GitLab down' => [null, 'open'],
    'opened but closed' => [['state' => 'closed', 'iid' => 7, 'sha' => PW_B, 'source_project_id' => 42, 'target_project_id' => 42, 'source_branch' => 'f', 'target_branch' => 'main'], 'open'],
    'closed but open' => [['state' => 'opened', 'iid' => 7, 'sha' => PW_B, 'source_project_id' => 42, 'target_project_id' => 42, 'source_branch' => 'f', 'target_branch' => 'main'], 'close'],
    'another target project' => [['state' => 'opened', 'iid' => 7, 'sha' => PW_B, 'source_project_id' => 42, 'target_project_id' => 43, 'source_branch' => 'f', 'target_branch' => 'main'], 'open'],
]);

test('a GitLab label approval names whoever GitLab says added the label', function (): void {
    Http::fake([GitProviderFake::GITLAB.'/api/v4/projects/42/members/all/11' => Http::response(['access_level' => 10])]);
    $this->glabMr = glabLiveMergeRequest(['source_project_id' => 1234, 'labels' => ['ui', 'preview']]);
    $this->glabLabelEvents = [['action' => 'add', 'label' => ['name' => 'preview'], 'user' => ['id' => 11, 'username' => 'mallory'], 'created_at' => now()->subMinutes(2)->toIso8601String()]];
    $labels = ['changes' => ['labels' => ['previous' => [['title' => 'ui']], 'current' => [['title' => 'ui'], ['title' => 'preview']]]]];

    // The payload claims a maintainer (user 9) added it.
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('update', extra: $labels));

    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Labeled
        && $event->senderLogin === 'mallory'
        && $event->senderPermission === 'read');

    // Without a label event, it is no approval.
    $this->glabLabelEvents = [];
    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('update', extra: $labels));
    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Edited);
});

test('a replayed GitLab label body does not reuse an old label approval', function (): void {
    // A maintainer added the label hours ago; a forged "just added" body
    // after new commits must not approve the new head with that old add.
    $this->glabMr = glabLiveMergeRequest(['source_project_id' => 1234, 'labels' => ['ui', 'preview']]);
    $this->glabLabelEvents = [['action' => 'add', 'label' => ['name' => 'preview'], 'user' => ['id' => 9, 'username' => 'grace'], 'created_at' => now()->subHours(3)->toIso8601String()]];
    $labels = ['changes' => ['labels' => ['previous' => [['title' => 'ui']], 'current' => [['title' => 'ui'], ['title' => 'preview']]]]];

    GitProviderFake::gitlabWebhook($this, $this->gitlab, 'Merge Request Hook', glabMergeRequest('update', extra: $labels));

    Event::assertNotDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Labeled);
    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Edited);
});

test('a Gitea/Forgejo push is verified by the HMAC of the raw body and normalized', function (string $header): void {
    GitProviderFake::giteaWebhook($this, $this->gitea, 'push', fgPush(), header: $header)->assertStatus(202);

    Event::assertDispatched(GitPushReceived::class, fn (GitPushReceived $event): bool => $event->installation->is($this->gitea)
        && $event->repositoryId === 11
        && $event->headCommit->message === 'Fix login'
        && $event->headCommit->authorLogin === 'ada'
        // Avatars only from the connection's origin or Gravatar.
        && $event->headCommit->authorAvatarUrl === null
        && $event->changedFiles === ['api/login.go']);
})->with(['Gitea' => ['X-Gitea-Signature'], 'Forgejo' => ['X-Forgejo-Signature']]);

test('Gitea webhooks fail closed', function (?string $secret): void {
    GitProviderFake::giteaWebhook($this, $this->gitea, 'push', fgPush(), secret: $secret)->assertUnauthorized();

    Event::assertNotDispatched(GitPushReceived::class);
})->with(['unsigned' => [null], 'wrong secret' => ['nope']]);

test('a Gitea pull request syncs; forks are detected by repository id and the permission is looked up', function (): void {
    Http::fake([GitProviderFake::GITEA.'/api/v1/repos/acme/api/collaborators/grace/permission' => Http::response(['permission' => 'read'])]);

    GitProviderFake::giteaWebhook($this, $this->gitea, 'pull_request_sync', fgPullRequest('synchronized'));
    GitProviderFake::giteaWebhook($this, $this->gitea, 'pull_request', fgPullRequest('opened', headRepo: 99));

    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Synchronize && ! $event->isFork && $event->number === 3);
    Event::assertDispatched(PullRequestEventReceived::class, fn (PullRequestEventReceived $event): bool => $event->action === PullRequestAction::Opened && $event->isFork && $event->authorPermission === 'read');
});

test('the generic git webhook verifies its HMAC and polls the repository now', function (): void {
    Queue::fake();
    $plain = GitProviderFake::connection($this->team, GitProviderKind::Git);
    $body = '{"ref":"refs/heads/main"}';

    GitProviderFake::post($this, '/webhooks/git/'.$plain->public_id, $body, ['X-Launchroom-Signature' => 'sha256='.hash_hmac('sha256', $body, 'wrong')])->assertUnauthorized();
    Queue::assertNothingPushed();

    GitProviderFake::post($this, '/webhooks/git/'.$plain->public_id, $body, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, GitProviderFake::secret($plain))])->assertStatus(202);
    Queue::assertPushed(PollConnectionNowJob::class, fn (PollConnectionNowJob $job): bool => $job->connectionId === $plain->id);
});

test('signature checks fail closed for empty secrets and headers', function (GitProviderKind $provider): void {
    $connections = resolve(GitProviders::class)->connection($provider);

    expect($connections->verifyWebhook('{}', '', 'secret'))->toBeFalse()
        ->and($connections->verifyWebhook('{}', 'x', ''))->toBeFalse()
        ->and(fn () => resolve(GitProviders::class)->connection(GitProviderKind::GitHub))->toThrow(LogicException::class);
})->with([GitProviderKind::GitLab, GitProviderKind::Gitea, GitProviderKind::Git]);
