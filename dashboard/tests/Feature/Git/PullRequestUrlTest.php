<?php

declare(strict_types=1);

use App\Data\Git\FilePullRequest;
use App\Data\Git\RepositoryRef;
use App\Enums\Git\GitProviderKind;
use App\Models\Team;
use App\Services\Git\GitProviders;
use App\Support\Git\PullRequestUrl;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitProviderFake;

/*
 * A pull request link from a git server's answer is only kept when it is
 * http(s) on the server's own origin (FRONTEND-3).
 */

test('pull request links must be http(s) and on the provider’s origin', function (): void {
    expect(PullRequestUrl::under('https://git.example.com/acme/web/pulls/3', 'https://git.example.com'))->toBe('https://git.example.com/acme/web/pulls/3')
        ->and(PullRequestUrl::under('https://git.example.com.evil.example/x', 'https://git.example.com'))->toBeNull()
        ->and(PullRequestUrl::under('https://evil.example/acme/web/pulls/3', 'https://git.example.com'))->toBeNull()
        ->and(PullRequestUrl::under('javascript:alert(1)//https://git.example.com/', 'https://git.example.com'))->toBeNull()
        ->and(PullRequestUrl::http('javascript:alert(1)'))->toBeNull()
        ->and(PullRequestUrl::http('data:text/html,x'))->toBeNull()
        ->and(PullRequestUrl::http("https://git.example.com/a\nb"))->toBeNull()
        ->and(PullRequestUrl::http(null))->toBeNull()
        ->and(PullRequestUrl::http('http://git.lan/acme/web/-/merge_requests/1'))->toBe('http://git.lan/acme/web/-/merge_requests/1');
});

test('a git server answering with another site or a javascript: URL gets the repository page instead', function (string $answer, string $expected): void {
    GitProviderFake::setUp();
    $connection = GitProviderFake::connection(Team::factory()->create(), GitProviderKind::Gitea);
    GitProviderFake::repository($connection, 11, 'acme/api');
    Http::fake([
        GitProviderFake::GITEA.'/api/v1/repos/acme/api/contents/*' => Http::sequence()->push([], 404)->push(['content' => []]),
        GitProviderFake::GITEA.'/api/v1/repos/acme/api/pulls' => Http::response(['number' => 3, 'html_url' => $answer]),
    ]);

    $url = resolve(GitProviders::class)->api(GitProviderKind::Gitea)->openFilePullRequest(
        new RepositoryRef(GitProviderKind::Gitea, $connection->team_id, $connection->id, 11, 'acme/api'),
        new FilePullRequest('Dockerfile', 'FROM scratch', 'launchroom/dockerfile-x', 'Add a Dockerfile', 'Add a Dockerfile', 'Body'),
    );

    expect($url)->toBe($expected);
})->with([
    'its own link' => [GitProviderFake::GITEA.'/acme/api/pulls/3', GitProviderFake::GITEA.'/acme/api/pulls/3'],
    'another site' => ['https://gitea-login.evil.example/acme/api/pulls/3', GitProviderFake::GITEA.'/acme/api'],
    'javascript:' => ['javascript:fetch(1)', GitProviderFake::GITEA.'/acme/api'],
]);
