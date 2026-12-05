<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Domains\AddDomain;
use App\Actions\Domains\RemoveDomain;
use App\Actions\Domains\SetDomainHsts;
use App\Actions\Domains\SetWwwRedirect;
use App\Actions\Domains\UpdateDomainRouting;
use App\Actions\Domains\VerifyDomain;
use App\Data\Canvas\AddDomainData;
use App\Data\Domains\DomainRoutingData;
use App\Data\Domains\UpdateDomainData;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\ToastType;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Custom domains of a service instance (Settings → Networking, docs/05 §5):
 * add (with its DNS records), live DNS verification, www redirect, typed
 * routing (D126-D128), remove.
 */
final class DomainController extends Controller
{
    public function store(Request $request, Project $project, Environment $environment, Service $service, AddDomainData $data, #[CurrentUser] User $user, AddDomain $addDomain): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('create', [Domain::class, $instance]);

        $domain = $addDomain->handle($instance, $data->hostname, $this->auditActor($request, $user), $data->redirectTo, $data->withWww, $data->redirect);

        Toast::success($domain->redirects()
            ? "{$domain->hostname} added. It redirects once its DNS points at your server."
            : "{$domain->hostname} added. It goes live with a certificate once its DNS points at your server.");

        return back();
    }

    /**
     * HSTS takes effect as a response header once the certificate is issued.
     */
    public function update(Request $request, Project $project, Environment $environment, Service $service, Domain $domain, UpdateDomainData $data, #[CurrentUser] User $user, SetWwwRedirect $setWwwRedirect, SetDomainHsts $setDomainHsts): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        RouteScope::domain($instance, $domain);
        Gate::authorize('update', $domain);

        if ($data->hsts !== null) {
            $enabled = $data->hsts;
            $setDomainHsts->handle($domain, $enabled, $this->auditActor($request, $user));

            Toast::success($enabled
                ? "Browsers will be told to use HTTPS for {$domain->hostname} once its certificate is issued."
                : "{$domain->hostname} no longer sends HSTS. Browsers that saw it keep HTTPS until it expires.");

            return back();
        }

        $enabled = (bool) $data->wwwRedirect;

        $setWwwRedirect->handle($domain, $enabled, $this->auditActor($request, $user));

        Toast::success($enabled
            ? "www.{$domain->hostname} now redirects to {$domain->hostname}."
            : "www.{$domain->hostname} no longer redirects.");

        return back();
    }

    /**
     * The domain's typed routing (D126-D128): second port, headers, IP
     * allow-list, path rules, or a redirect domain's target. Applies at once.
     */
    public function routing(Request $request, Project $project, Environment $environment, Service $service, Domain $domain, DomainRoutingData $data, #[CurrentUser] User $user, UpdateDomainRouting $updateRouting): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        RouteScope::domain($instance, $domain);
        Gate::authorize('update', $domain);

        $updateRouting->handle($domain, $data, $this->auditActor($request, $user));

        Toast::success("Routing of {$domain->hostname} saved. It applies without a deploy.");

        return back();
    }

    /**
     * Re-check the DNS now (also runs periodically).
     */
    public function verify(Request $request, Project $project, Environment $environment, Service $service, Domain $domain, VerifyDomain $verifyDomain): RedirectResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        RouteScope::domain($instance, $domain);
        Gate::authorize('update', $domain);

        $result = $verifyDomain->handle($domain);

        // The guided add-domain flow re-checks by itself: no toast per check.
        if ($request->boolean('quiet')) {
            return back();
        }

        Toast::flash($result?->status === DnsCheckStatus::Ok ? ToastType::Success : ToastType::Info, $result->message ?? 'Only custom domains are checked.');

        return back();
    }

    public function destroy(Request $request, Project $project, Environment $environment, Service $service, Domain $domain, #[CurrentUser] User $user, RemoveDomain $removeDomain): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        RouteScope::domain($instance, $domain);
        Gate::authorize('delete', $domain);

        $removeDomain->handle($domain, $this->auditActor($request, $user));

        Toast::success("{$domain->hostname} removed. It no longer routes traffic.");

        return back();
    }
}
