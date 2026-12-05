<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Data\Alerts\AlertMessage;
use App\Enums\Alerts\AlertDeliveryEvent;
use App\Enums\Imports\ImportRunStatus;
use App\Models\Alerts\Alert;
use App\Models\Deployment;
use App\Models\Imports\ImportRun;
use App\Models\Previews\Preview;
use App\Models\Team;
use App\Queries\CanvasGraph;
use App\Support\Links;
use Carbon\CarbonImmutable;

/**
 * Builds {@see AlertMessage}s from alerts (and the test message). Relations
 * must be loaded by the caller (models are strict).
 */
final readonly class AlertMessages
{
    public function forAlert(Alert $alert, AlertDeliveryEvent $event, Team $team): AlertMessage
    {
        $summary = $event === AlertDeliveryEvent::Resolved
            ? ($alert->resolve_reason ?? 'It is back to normal.')
            : $alert->summary;
        $url = $this->absolute($alert->href ?? '/activity');
        $service = $alert->serviceInstance?->service;
        $context = array_values(array_filter([
            $alert->project?->name,
            $alert->environment?->name,
            $service?->name,
            $alert->server?->name,
        ], static fn (?string $part): bool => $part !== null && $part !== ''));

        return new AlertMessage(
            event: $event,
            title: $alert->title,
            summary: $summary,
            severity: $alert->severity,
            url: $url,
            facts: $alert->facts,
            context: $context,
            payload: [
                'type' => $event->type(),
                'id' => $alert->public_id,
                'rule' => $alert->rule->value,
                'severity' => $alert->severity->value,
                'status' => $alert->status->value,
                'title' => $alert->title,
                'summary' => $summary,
                'url' => $url,
                'team' => ['id' => $team->public_id, 'name' => $team->name],
                'project' => $alert->project === null ? null : ['id' => $alert->project->public_id, 'name' => $alert->project->name],
                'environment' => $alert->environment === null ? null : ['id' => $alert->environment->public_id, 'name' => $alert->environment->name],
                'service' => $service === null ? null : ['id' => $service->public_id, 'name' => $service->name],
                'server' => $alert->server === null ? null : ['id' => $alert->server->public_id, 'name' => $alert->server->name],
                'facts' => (object) $alert->facts,
                'openedAt' => $alert->opened_at->toIso8601ZuluString(),
                'resolvedAt' => $alert->resolved_at?->toIso8601ZuluString(),
                'sentAt' => CarbonImmutable::now()->toIso8601ZuluString(),
            ],
        );
    }

    /**
     * Deploy news a channel subscribed to (D124): "web is live in production"
     * with the address, a rollback, or a pull request's preview. Needs the
     * deployment's environment.project and serviceInstance.service.domains.
     */
    public function forDeployment(Deployment $deployment, AlertDeliveryEvent $event, Team $team, ?Preview $preview = null): AlertMessage
    {
        $environment = $deployment->environment;
        $instance = $deployment->serviceInstance;
        $service = $instance->service;
        $hostname = CanvasGraph::primaryDomain($instance);
        $address = $hostname !== null ? 'https://'.$hostname : null;
        $sha = $deployment->commit_sha !== null ? substr($deployment->commit_sha, 0, 7) : null;
        $commit = $deployment->commit_message !== null ? trim((string) strtok($deployment->commit_message, "\n")) : null;
        $change = trim(implode(' ', array_filter([$sha, $commit !== '' ? $commit : null, $sha === null && $commit === null ? $deployment->title : null])));

        [$title, $summary] = match ($event) {
            AlertDeliveryEvent::RolledBack => [
                "{$service->name} was rolled back in {$environment->name}",
                rtrim((string) $deployment->rollback_reason).' The previous version is live again.',
            ],
            AlertDeliveryEvent::PreviewReady => [
                $preview instanceof Preview ? "Preview of #{$preview->pr_number} is ready" : "Preview {$environment->name} is ready",
                $preview instanceof Preview ? $preview->title : ($change !== '' ? $change : 'Every service of it is live.'),
            ],
            default => [
                "{$service->name} is live in {$environment->name}",
                $change !== '' ? $change : 'A new version is live.',
            ],
        };

        $url = $this->absolute(Links::deployment($deployment));
        $facts = array_filter(['Address' => $address, 'Commit' => $sha], static fn (?string $value): bool => $value !== null);

        return new AlertMessage(
            event: $event,
            title: $title,
            summary: mb_substr($summary, 0, 1000),
            severity: null,
            url: $url,
            facts: $facts,
            context: array_values(array_filter([$environment->project->name, $environment->name, $service->name])),
            payload: [
                'type' => $event->type(),
                'id' => $deployment->public_id,
                'rule' => null,
                'severity' => null,
                'status' => $deployment->status->value,
                'title' => $title,
                'summary' => mb_substr($summary, 0, 1000),
                'url' => $url,
                'address' => $address,
                'team' => ['id' => $team->public_id, 'name' => $team->name],
                'project' => ['id' => $environment->project->public_id, 'name' => $environment->project->name],
                'environment' => ['id' => $environment->public_id, 'name' => $environment->name],
                'service' => ['id' => $service->public_id, 'name' => $service->name],
                'server' => null,
                'pullRequest' => $preview instanceof Preview ? ['number' => $preview->pr_number, 'title' => $preview->title, 'url' => $preview->pullRequestUrl()] : null,
                'facts' => (object) $facts,
                'openedAt' => null,
                'resolvedAt' => null,
                'sentAt' => CarbonImmutable::now()->toIso8601ZuluString(),
            ],
        );
    }

    /**
     * Import news a channel subscribed to (D134): an import finished, or
     * waits for the user. Counts and the source's label only, never a
     * value read from it.
     */
    public function forImport(ImportRun $run, AlertDeliveryEvent $event, Team $team): AlertMessage
    {
        $issues = $run->status === ImportRunStatus::FinishedWithIssues;
        [$title, $summary] = $event === AlertDeliveryEvent::ImportNeedsYou
            ? ["The import from {$run->source_label} needs you", 'It waits for an answer, an upload or a retry.']
            : [$issues ? "The import from {$run->source_label} finished with issues" : "The import from {$run->source_label} finished", "{$run->projects_ready} of {$run->projects_total} projects run here.".($issues ? ' Some items failed or were skipped.' : '')];
        $url = $this->absolute(route('imports.show', $run, false));
        $facts = ['Projects' => "{$run->projects_ready} of {$run->projects_total}"];

        return new AlertMessage(
            event: $event,
            title: $title,
            summary: $summary,
            severity: null,
            url: $url,
            facts: $facts,
            context: [$run->source_label],
            payload: [
                'type' => $event->type(),
                'id' => $run->public_id,
                'rule' => null,
                'severity' => null,
                'status' => $run->status->value,
                'title' => $title,
                'summary' => $summary,
                'url' => $url,
                'address' => null,
                'team' => ['id' => $team->public_id, 'name' => $team->name],
                'project' => null,
                'environment' => null,
                'service' => null,
                'server' => null,
                'pullRequest' => null,
                'facts' => (object) $facts,
                'openedAt' => $run->started_at?->toIso8601ZuluString(),
                'resolvedAt' => $run->finished_at?->toIso8601ZuluString(),
                'sentAt' => CarbonImmutable::now()->toIso8601ZuluString(),
            ],
        );
    }

    public function test(Team $team): AlertMessage
    {
        $title = 'launchroom can reach you here';
        $summary = 'This is a test from Settings → Notifications. Alerts will look like this.';
        $url = $this->absolute(route('notifications.edit', absolute: false));

        return new AlertMessage(
            event: AlertDeliveryEvent::Test,
            title: $title,
            summary: $summary,
            severity: null,
            url: $url,
            facts: [],
            context: [$team->name],
            payload: [
                'type' => AlertDeliveryEvent::Test->type(),
                'id' => null,
                'rule' => null,
                'severity' => null,
                'status' => null,
                'title' => $title,
                'summary' => $summary,
                'url' => $url,
                'team' => ['id' => $team->public_id, 'name' => $team->name],
                'project' => null,
                'environment' => null,
                'service' => null,
                'server' => null,
                'facts' => (object) [],
                'openedAt' => null,
                'resolvedAt' => null,
                'sentAt' => CarbonImmutable::now()->toIso8601ZuluString(),
            ],
        );
    }

    private function absolute(string $href): string
    {
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }

        return rtrim(config()->string('app.url'), '/').'/'.ltrim($href, '/');
    }
}
