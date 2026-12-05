<?php

declare(strict_types=1);

namespace App\Http\Controllers\Traces;

use App\Actions\Traces\DecodeTrace;
use App\Data\Traces\RequestTraceData;
use App\Data\Traces\TraceQueryData;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\Team;
use App\Models\User;
use App\Queries\Traces\FindRecentRequest;
use App\Queries\Traces\RequestTraceView;
use App\Support\Traces\DecodedTrace;
use App\Support\Traces\TraceCodec;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * `/trace` (docs/23 §6): paste a ray (the `X-Launchroom-Ray` header) and see
 * the request's path. With `?t=` the ray is decoded here, so a link can be
 * shared with a teammate; anything the member can't see, or that isn't a
 * ray, gets one answer (TraceCodec::NOT_READABLE), a ray in a newer format
 * TraceCodec::NEWER. With `?url=` (and `at`) and no ray: "Find a recent
 * request" for that address (FindRecentRequest).
 */
final class RequestTraceController extends Controller
{
    public function show(TraceQueryData $query, #[CurrentTeam] Team $team, #[CurrentUser] User $user, DecodeTrace $decode, RequestTraceView $view, FindRecentRequest $find): Response
    {
        Gate::authorize('view', $team);
        $input = trim($query->t ?? '');

        if ($input === '') {
            $url = trim($query->url ?? '');
            $at = $query->at !== null ? CarbonImmutable::parse($query->at) : null;

            return Inertia::render('trace', [
                'team' => ['name' => $team->name],
                ...($url === '' ? [] : [
                    'find' => $find->handle($url, $at, $team, $user),
                    'findInput' => ['url' => mb_substr($url, 0, 2048), 'at' => $query->at],
                ]),
            ]);
        }

        $decoded = $decode->handle($input, $team);
        $trace = $decoded instanceof DecodedTrace ? $view->handle($decoded, $team, $user) : null;

        return Inertia::render('trace', [
            'team' => ['name' => $team->name],
            'input' => mb_substr($input, 0, TraceCodec::MAX_INPUT),
            ...($trace instanceof RequestTraceData ? ['trace' => $trace] : ['error' => TraceCodec::refusal($input)]),
        ]);
    }
}
