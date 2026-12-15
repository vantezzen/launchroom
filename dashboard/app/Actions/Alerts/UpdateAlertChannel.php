<?php

declare(strict_types=1);

namespace App\Actions\Alerts;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Alerts\AlertChannelUpdateInput;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\Alerts\AlertDeliveryEvent;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\AuditAction;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Alerts\AlertChannel;
use App\Services\Alerts\ChannelSecret;
use App\Services\Alerts\ChannelTargets;
use App\Services\Alerts\FallbackWatchdog;
use App\Services\Crypto\SealedColumns;
use App\Support\Alerts\ChannelUrls;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Support\Facades\DB;

/**
 * Changes a channel: name, pause/resume, minimum severity, the deploy news
 * it hears (D124), addresses, a new URL, or a new webhook signing secret
 * (returned once). A blank URL keeps
 * the stored one; a new one turns "allow private hosts" off.
 */
final readonly class UpdateAlertChannel
{
    public function __construct(
        private ChannelTargets $targets,
        private SealedColumns $sealed,
        private RecordAuditEvent $audit,
        private FallbackWatchdog $watchdog,
    ) {}

    /**
     * @return string|null the new signing secret, when one was generated
     */
    public function handle(AlertChannel $channel, AlertChannelUpdateInput $input, AuditActor $actor): ?string
    {
        if ($input->rotateSecret && $channel->kind !== AlertChannelKind::Webhook) {
            throw DomainRuleViolation::on('rotateSecret', 'Only webhooks have a signing secret.');
        }

        $url = $channel->kind->hasSecret() && trim((string) $input->secretUrl) !== '' ? $this->targets->url($channel->kind, $input->secretUrl) : null;
        $recipients = $channel->kind === AlertChannelKind::Email && $input->recipients !== null ? $this->targets->recipients($input->recipients) : null;

        $secret = DB::transaction(function () use ($channel, $input, $actor, $url, $recipients): ?string {
            $changed = [];
            $signing = null;

            if ($input->name !== null && trim($input->name) !== '') {
                $channel->name = trim($input->name);
                $changed[] = 'name';
            }

            if ($input->enabled !== null) {
                $channel->enabled = $input->enabled;
                $changed[] = $input->enabled ? 'resumed' : 'paused';
            }

            if ($input->minSeverity instanceof AlertSeverity) {
                $channel->min_severity = $input->minSeverity;
                $changed[] = 'minSeverity';
            }

            $events = $input->eventList();

            if ($events !== null) {
                $channel->events = array_map(static fn (AlertDeliveryEvent $event): string => $event->value, $events);
                $changed[] = 'events';
            }

            if ($recipients !== null) {
                $channel->recipients = $recipients;
                $changed[] = 'recipients';
            }

            if ($url !== null || $input->rotateSecret) {
                $current = ChannelSecret::of($this->sealed->revealJson($channel, 'secret'));
                $signing = $input->rotateSecret ? WebhookSignature::generateSecret() : $current->signingSecret;
                $target = $url ?? $current->url;
                $this->sealed->sealJson($channel, 'secret', new ChannelSecret($target, $signing)->toArray(), $this->sealed->newKey($channel));
                $channel->target_hint = ChannelUrls::hint($target);
                $changed[] = $url !== null ? 'url' : 'signingSecret';
            }

            // An instance owner allowed private hosts for the URL they saw
            // (SetFallbackChannel, docs/09 R5): a new URL needs that decision
            // again, so the approval never carries over to another endpoint.
            if ($url !== null && $channel->allow_private_hosts) {
                $channel->allow_private_hosts = false;
                $changed[] = 'allowPrivateHostsOff';
            }

            $channel->save();

            if ($changed !== []) {
                $this->audit->handle(new AuditEntryData(
                    action: AuditAction::AlertChannelUpdated,
                    actor: $actor,
                    teamId: $channel->team_id,
                    subjectType: 'alert_channel',
                    subjectId: $channel->public_id,
                    meta: ['changed' => $changed],
                ));
            }

            return $input->rotateSecret ? $signing : null;
        });

        // The fallback channel is sealed into the watchdog servers' desired state.
        if ($channel->fallback && ($url !== null || $recipients !== null || $input->enabled !== null)) {
            NodeStateInvalidated::servers($this->watchdog->servers());
        }

        return $secret;
    }
}
