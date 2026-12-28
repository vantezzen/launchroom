import type { StatusState } from '@/components/status';
import { deploymentStatus } from '@/components/status';
import { relativeTime, elapsedSeconds } from '@/lib/format';
import { vocabulary } from '@/lib/vocabulary';

type DeploymentStatus = App.Enums.DeploymentStatus;
type DeploymentTrigger = App.Enums.DeploymentTrigger;

function deploymentState(status: DeploymentStatus): StatusState {
    return deploymentStatus[status].state;
}

export function isInProgress(status: DeploymentStatus): boolean {
    return vocabulary.DeploymentStatus[status].isUnfinished;
}

export function isCancellable(status: DeploymentStatus): boolean {
    return vocabulary.DeploymentStatus[status].isCancellable;
}

const triggerLabels: Record<DeploymentTrigger, string> = {
    push: 'Push',
    pr: 'Pull request',
    tag: 'Tag',
    manual: 'Redeploy',
    rollback: 'Rollback',
    promote: 'Promote',
    config: 'Config change',
    api: 'API',
    restart: 'Restart',
    start: 'Start',
    update: 'Update',
    security_update: 'Security update',
};

export function triggerLabel(trigger: DeploymentTrigger): string {
    return triggerLabels[trigger];
}

export function firstLine(text: string | null): string | null {
    if (text === null) {
        return null;
    }

    const line = text.split(/\r?\n/).find((part) => part.trim() !== '');

    return line?.trim() ?? null;
}

/**
 * What the deployment is about (D118): what changed when launchroom knows
 * it ("GREETING added", "First deploy"), else the commit's subject, else
 * what started it.
 */
export function deploymentTitle(
    deployment: Pick<
        App.Data.Deployments.DeploymentSummaryData,
        'title' | 'commitMessage' | 'trigger'
    >,
): string {
    return (
        deployment.title ??
        firstLine(deployment.commitMessage) ??
        (deployment.trigger === 'config'
            ? 'Changes applied'
            : deployment.trigger === 'rollback'
              ? 'Rollback'
              : deployment.trigger === 'manual'
                ? 'Redeploy'
                : deployment.trigger === 'restart'
                  ? 'Restart'
                  : deployment.trigger === 'start'
                    ? 'Start'
                    : triggerLabel(deployment.trigger))
    );
}

/** How another deployment of the same commit is named: "Replaced by a rollback 2 hours ago". */
export function deploymentNoun(trigger: DeploymentTrigger): string {
    const nouns: Record<DeploymentTrigger, string> = {
        push: 'a push',
        pr: 'a pull request',
        tag: 'a tag',
        manual: 'a redeploy',
        rollback: 'a rollback',
        promote: 'a promotion',
        config: 'a settings change',
        api: 'a redeploy',
        restart: 'a restart',
        start: 'a start',
        update: 'an update',
        security_update: 'a security update',
    };

    return nouns[trigger];
}

/** "main" from "refs/heads/main". */
export function branchName(ref: string | null): string | null {
    return ref === null ? null : ref.replace(/^refs\/(heads|tags)\//, '');
}

/** Who or what started it, in words: "pushed by jonas", "redeployed by Ada". */
export function startedBy(
    deployment: App.Data.Deployments.DeploymentSummaryData,
): string {
    const who = deployment.actorName ?? deployment.commitAuthor;
    const verb: Record<DeploymentTrigger, string> = {
        push: 'pushed',
        pr: 'opened',
        tag: 'tagged',
        manual: 'redeployed',
        rollback: 'rolled back',
        promote: 'promoted',
        config: 'deployed',
        api: 'deployed',
        restart: 'restarted',
        start: 'started',
        update: 'updated',
        security_update: 'updated by launchroom',
    };

    // Probation rolled it back (docs/04 §8): no person did.
    if (deployment.trigger === 'rollback' && deployment.rollbackReason) {
        return 'rolled back automatically';
    }

    return who
        ? `${verb[deployment.trigger]} by ${who}`
        : deployment.trigger === 'config'
          ? 'changes applied'
          : verb[deployment.trigger];
}

/** "Watching until 14:32": a live deployment in probation after going live (docs/04 §8). */
export function probationLine(
    deployment: App.Data.Deployments.DeploymentSummaryData,
    now = Date.now(),
): string | null {
    if (deployment.status !== 'active' || !deployment.probationUntil) {
        return null;
    }

    const until = new Date(deployment.probationUntil);

    if (Number.isNaN(until.getTime()) || until.getTime() <= now) {
        return null;
    }

    const time = until.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });

    return `Watching for problems until ${time}. If it keeps crashing, launchroom rolls back once.`;
}

/** Total seconds so far for a running deployment, else the recorded duration. */
export function deploymentSeconds(
    deployment: App.Data.Deployments.DeploymentSummaryData,
    now = Date.now(),
): number | null {
    if (deployment.durationSeconds !== null) {
        return deployment.durationSeconds;
    }

    return deployment.startedAt
        ? elapsedSeconds(deployment.startedAt, deployment.finishedAt, now)
        : null;
}

/** The live deployment of a running service: its containers serve (a stopped service's don't, D68). */
export function isServing(
    deployment: App.Data.Deployments.DeploymentSummaryData,
): boolean {
    return deployment.isActive && deployment.stopped === null;
}

/** The Status component's state for a row: idle for a stopped service's version, active for the serving one. */
export function deploymentStatusState(
    deployment: App.Data.Deployments.DeploymentSummaryData,
): StatusState {
    if (deployment.stopped !== null) {
        return 'idle';
    }

    // launchroom rolled back from it: as loud as a failure (D118).
    if (deployment.rolledBackBecause) {
        return 'failed';
    }

    return deployment.isActive ? 'active' : deploymentState(deployment.status);
}

/** "Stopped by Ada 5 minutes ago" (D68). */
export function stoppedLine(
    stopped: App.Data.Deployments.ServiceStoppedData,
    now: number = Date.now(),
): string {
    // Under a minute (or a clock slightly ahead of this one): no seconds count.
    const when =
        now - Date.parse(stopped.at) < 60_000
            ? 'a moment ago'
            : relativeTime(stopped.at, now);

    return stopped.by ? `Stopped by ${stopped.by} ${when}` : `Stopped ${when}`;
}

/** The status word of a deployment (design-system §3.3): "Live" for the serving one, "Stopped" when its service is stopped. */
export function deploymentWord(
    deployment: App.Data.Deployments.DeploymentSummaryData,
): string {
    if (deployment.stopped !== null) {
        return 'Stopped';
    }

    if (deployment.isActive) {
        return 'Live';
    }

    if (deployment.rolledBackBecause) {
        return 'Rolled back';
    }

    // A queued push may be waiting for its commit's checks (D111).
    if (deployment.status === 'queued') {
        return deployment.statusLabel;
    }

    return deploymentStatus[deployment.status].label;
}

/**
 * The deployment page's title by outcome (D118): "Live on fra-1",
 * "Failed at Build", "Building"; what it is about becomes the subtitle.
 */
export function outcomeTitle(
    deployment: App.Data.Deployments.DeploymentSummaryData,
    options: { servers?: string[]; failedStep?: string | null } = {},
): string {
    const servers = options.servers ?? [];
    const where =
        servers.length === 0
            ? ''
            : servers.length === 1
              ? ` on ${servers[0]}`
              : ` on ${servers.length} servers`;

    if (deployment.stopped !== null) {
        return 'Stopped';
    }

    switch (deployment.status) {
        case 'active':
            return deployment.isActive ? `Live${where}` : 'Was live';
        case 'failed':
            return deployment.rollbackReason
                ? 'Rolled back'
                : options.failedStep
                  ? `Failed at ${options.failedStep}`
                  : 'Failed';
        case 'superseded':
            return deployment.rolledBackBecause ? 'Rolled back' : 'Replaced';
        case 'cancelled':
            return 'Cancelled';
        case 'ready':
            return 'Ready to promote';
        case 'queued':
            return deployment.statusLabel;
        default:
            return deployment.statusLabel;
    }
}
