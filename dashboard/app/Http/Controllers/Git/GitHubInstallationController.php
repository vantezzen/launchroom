<?php

declare(strict_types=1);

namespace App\Http\Controllers\Git;

use App\Actions\Git\LinkGitHubInstallation;
use App\Enums\Instance\OnboardingScope;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Jobs\Git\RefreshInstallationRepositoriesJob;
use App\Models\Git\GitHubInstallation;
use App\Models\Team;
use App\Models\User;
use App\Queries\OnboardingChecklist;
use App\Services\Git\Providers\GitHub\Exceptions\GitHubRequestFailed;
use App\Support\Git\GitHubReturnTo;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class GitHubInstallationController extends Controller
{
    /**
     * GitHub's setup URL after installing the app. `installation_id` is
     * untrusted input; the action verifies it with GitHub (docs/09 R18).
     */
    public function setup(Request $request, #[CurrentUser] User $user, LinkGitHubInstallation $link, #[CurrentTeam] Team $team, OnboardingChecklist $checklist): RedirectResponse
    {
        Gate::authorize('create', [GitHubInstallation::class, $team]);
        // GitHub passes the install link's `state` through: an allow-listed
        // key for where the flow started (onboarding or Settings → Git).
        $back = GitHubReturnTo::route($request->query('state'));
        if ($back === 'onboarding.show' && ! $checklist->scopeFor($user, $team) instanceof OnboardingScope) {
            $back = 'git.edit';
        }

        if ($request->query('setup_action') === 'request') {
            Toast::info('Installation requested. An owner of the GitHub account has to approve it.');

            return to_route($back);
        }

        $installationId = $request->query('installation_id');

        if (! is_string($installationId) || preg_match('/^[1-9][0-9]{0,18}$/D', $installationId) !== 1) {
            return to_route($back)->withErrors(['github' => 'GitHub didn’t send a valid installation.']);
        }

        try {
            $installation = $link->handle($team, (int) $installationId, $this->auditActor($request, $user));
        } catch (DomainRuleViolation $e) {
            return to_route($back)->withErrors([$e->field => $e->getMessage()]);
        } catch (GitHubRequestFailed) {
            return to_route($back)->withErrors(['github' => 'GitHub couldn’t be reached to confirm the installation. Try again from GitHub.']);
        }

        Toast::success("Installed on {$installation->account_login}.");

        return to_route($back);
    }

    public function refresh(GitHubInstallation $githubInstallation): RedirectResponse
    {
        Gate::authorize('refresh', $githubInstallation);

        dispatch(new RefreshInstallationRepositoriesJob($githubInstallation->id));

        Toast::success('Refreshing repositories from GitHub.');

        return back();
    }
}
