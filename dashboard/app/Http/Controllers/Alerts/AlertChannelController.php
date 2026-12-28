<?php

declare(strict_types=1);

namespace App\Http\Controllers\Alerts;

use App\Actions\Alerts\CreateAlertChannel;
use App\Actions\Alerts\DeleteAlertChannel;
use App\Actions\Alerts\SendTestNotification;
use App\Actions\Alerts\SetFallbackChannel;
use App\Actions\Alerts\UpdateAlertChannel;
use App\Data\Alerts\AlertChannelInput;
use App\Data\Alerts\AlertChannelUpdateInput;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\Alerts\AlertDeliveryStatus;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Alerts\AlertChannel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Notification channels (docs/15 §3.5–3.6). A new webhook's signing secret
 * is flashed once (`alertSigningSecret`) and never shown again.
 */
final class AlertChannelController extends Controller
{
    public function store(Request $request, AlertChannelInput $input, #[CurrentUser] User $user, CreateAlertChannel $create, SendTestNotification $send, #[CurrentTeam] Team $team): RedirectResponse
    {
        Gate::authorize('create', [AlertChannel::class, $team]);

        $created = $create->handle($team, $input, $user, $this->auditActor($request, $user));

        if ($created->signingSecret !== null) {
            Inertia::flash('alertSigningSecret', ['channel' => $created->channel->public_id, 'secret' => $created->signingSecret]);
        }

        Inertia::flash('alertChannelCreated', $created->channel->public_id);

        if ($input->sendTest) {
            $this->flashTest($created->channel, $send);
        } else {
            Toast::success('Added. Send a test to make sure it arrives.');
        }

        return back();
    }

    public function update(Request $request, AlertChannel $alertChannel, AlertChannelUpdateInput $input, #[CurrentUser] User $user, UpdateAlertChannel $update, SetFallbackChannel $setFallback): RedirectResponse
    {
        Gate::authorize('update', $alertChannel);

        if ($input->fallback !== null) {
            // Instance-wide (launchroom's own notifications): instance owners only.
            Gate::authorize('manageInstance');
            $setFallback->handle($alertChannel, $input->fallback, $input->allowPrivateHosts ?? false, $this->auditActor($request, $user));
            Toast::success($input->fallback ? "launchroom also uses {$alertChannel->name} when the dashboard is down." : "{$alertChannel->name} is no longer used when the dashboard is down.");

            return back();
        }

        $secret = $update->handle($alertChannel, $input, $this->auditActor($request, $user));

        if ($secret !== null) {
            Inertia::flash('alertSigningSecret', ['channel' => $alertChannel->public_id, 'secret' => $secret]);
        }

        Toast::success(match (true) {
            $input->enabled === false => "{$alertChannel->name} is paused.",
            $input->enabled === true => "{$alertChannel->name} gets alerts again.",
            $secret !== null => 'New signing secret created. Update your receiver, because the old secret no longer works.',
            default => 'Saved.',
        });

        return back();
    }

    public function destroy(Request $request, AlertChannel $alertChannel, #[CurrentUser] User $user, DeleteAlertChannel $delete): RedirectResponse
    {
        Gate::authorize('delete', $alertChannel);

        $delete->handle($alertChannel, $this->auditActor($request, $user));

        Toast::success("Removed {$alertChannel->name}.");

        return back();
    }

    public function test(AlertChannel $alertChannel, SendTestNotification $send): RedirectResponse
    {
        Gate::authorize('test', $alertChannel);

        $this->flashTest($alertChannel, $send);

        return back();
    }

    /** Shown in the channel's row, where the button was (docs/15 §3.6). */
    private function flashTest(AlertChannel $channel, SendTestNotification $send): void
    {
        $delivery = $send->handle($channel);
        $sent = $delivery->status === AlertDeliveryStatus::Sent;

        Inertia::flash('alertTestResult', [
            'channel' => $channel->public_id,
            'ok' => $sent,
            'message' => $sent ? $this->sentLine($channel) : ($delivery->error ?? 'The test could not be sent.'),
        ]);
    }

    /** "Sent. Check #ops in Slack." in the reader's words for each kind. */
    private function sentLine(AlertChannel $channel): string
    {
        return match ($channel->kind) {
            AlertChannelKind::Email => 'Sent. Check the inbox, and the spam folder if it isn’t there in a minute.',
            AlertChannelKind::Slack => 'Sent. Check the Slack channel this webhook posts to.',
            AlertChannelKind::Discord => 'Sent. Check the Discord channel this webhook posts to.',
            AlertChannelKind::Webhook => 'Sent. Your receiver answered with a success code.',
        };
    }
}
