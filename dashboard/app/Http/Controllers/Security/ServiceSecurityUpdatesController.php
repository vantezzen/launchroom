<?php

declare(strict_types=1);

namespace App\Http\Controllers\Security;

use App\Actions\Security\SetSecurityUpdates;
use App\Data\Security\SetSecurityUpdatesData;
use App\Enums\ServiceKind;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Settings → Build → Security updates of an app (D140, docs/04 §15).
 * Needs the permission to change the service.
 */
final class ServiceSecurityUpdatesController extends Controller
{
    public function update(Request $request, Project $project, Environment $environment, Service $service, SetSecurityUpdatesData $data, #[CurrentUser] User $user, SetSecurityUpdates $set): JsonResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);

        if ($service->kind !== ServiceKind::App) {
            throw DomainRuleViolation::on('enabled', 'Security updates belong to the app a process runs on. Change them there.');
        }

        $instance = $set->handle($instance, $data->enabled, $this->auditActor($request, $user));

        return new JsonResponse(['enabled' => $instance->security_updates]);
    }
}
