<?php

declare(strict_types=1);

namespace App\Http\Controllers\Templates;

use App\Actions\Templates\CheckTeamTemplateForUpdate;
use App\Actions\Templates\DeleteTeamTemplate;
use App\Actions\Templates\SaveTeamTemplate;
use App\Actions\Templates\UpdateTeamTemplate;
use App\Data\Templates\TeamTemplateInput;
use App\Data\Templates\TemplateCheckData;
use App\Enums\Templates\TeamTemplateSource;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use App\Models\User;
use App\Services\Templates\TeamTemplateChecks;
use App\Services\Templates\TemplateFetcher;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Add your own template" (D136, docs/17 §3.6): the live check while a
 * file is uploaded, pasted or read from a URL, saving it to the team's
 * shelf, "Check for updates" on URL templates and removing one. A template
 * of another team is never reachable here: the bound row must belong to the
 * current team.
 */
final class TeamTemplateController extends Controller
{
    /**
     * The live check: pure, nothing is stored. A file that can't be read
     * is part of the answer, not a failure.
     */
    public function check(TeamTemplateInput $input, TeamTemplateChecks $checks, TemplateFetcher $fetcher, #[CurrentTeam] Team $team): JsonResponse
    {
        Gate::authorize('create', [TeamTemplate::class, $team]);

        try {
            ['content' => $content, 'url' => $url] = $this->read($input, $fetcher);
        } catch (DomainRuleViolation $e) {
            return new JsonResponse(new TemplateCheckData(url: $input->url === null ? null : TemplateFetcher::normalize($input->url), error: $e->getMessage()));
        }

        return new JsonResponse($checks->check($team, $content, $url));
    }

    public function store(Request $request, TeamTemplateInput $input, TemplateFetcher $fetcher, SaveTeamTemplate $save, #[CurrentTeam] Team $team, #[CurrentUser] User $user): RedirectResponse
    {
        Gate::authorize('create', [TeamTemplate::class, $team]);

        ['content' => $content, 'url' => $url] = $this->read($input, $fetcher);
        $template = $save->handle($team, $input->source, $content, $url, $user, $this->auditActor($request, $user));

        Toast::success("{$template->name} is in your templates.");

        return back();
    }

    public function checkUpdate(TeamTemplate $teamTemplate, CheckTeamTemplateForUpdate $check, #[CurrentTeam] Team $team): JsonResponse
    {
        $this->ownedByTeam($teamTemplate, $team);
        Gate::authorize('update', $teamTemplate);

        return new JsonResponse($check->handle($teamTemplate));
    }

    public function update(Request $request, TeamTemplate $teamTemplate, UpdateTeamTemplate $update, #[CurrentTeam] Team $team, #[CurrentUser] User $user): RedirectResponse
    {
        $this->ownedByTeam($teamTemplate, $team);
        Gate::authorize('update', $teamTemplate);

        $request->validate(['sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/']]);
        $template = $update->handle($teamTemplate, $request->string('sha256')->toString(), $user, $this->auditActor($request, $user));

        Toast::success("{$template->name} is up to date.");

        return back();
    }

    public function destroy(Request $request, TeamTemplate $teamTemplate, DeleteTeamTemplate $delete, #[CurrentTeam] Team $team, #[CurrentUser] User $user): RedirectResponse
    {
        $this->ownedByTeam($teamTemplate, $team);
        Gate::authorize('delete', $teamTemplate);

        $delete->handle($teamTemplate, $this->auditActor($request, $user));

        Toast::success("{$teamTemplate->name} is no longer in your templates. Projects created from it keep running.");

        return back();
    }

    /**
     * The file's content, read from its URL for URL templates.
     *
     * @return array{content: string, url: string|null}
     *
     * @throws DomainRuleViolation
     */
    private function read(TeamTemplateInput $input, TemplateFetcher $fetcher): array
    {
        if ($input->source === TeamTemplateSource::Url) {
            $fetched = $fetcher->fetch($input->url ?? '');

            return ['content' => $fetched['content'], 'url' => $fetched['url']];
        }

        return ['content' => $input->content ?? '', 'url' => null];
    }

    private function ownedByTeam(TeamTemplate $template, Team $team): void
    {
        abort_unless($template->team_id === $team->id, 404);
    }
}
