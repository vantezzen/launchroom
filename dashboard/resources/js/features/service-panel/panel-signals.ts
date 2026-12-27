/**
 * What the service panel's title row shows next to the status (docs/08
 * §13): the open alerts and security updates (Action needed findings) that
 * say something the status doesn't. An alert that repeats the status ("Deploy failed" beside
 * "Failed", "Unhealthy" beside "Unhealthy") is left out, so one state has
 * one indicator.
 */

type Alert = App.Data.Alerts.OpenAlertData;

export type Signal = {
    severity: string;
    label: string;
    title: string;
    href: string | null;
};

type Reason = App.Enums.NodeStatusReason;

/** Status reasons that already say what an alert of the rule says. */
const SAID_BY_STATUS: Partial<Record<App.Enums.Alerts.AlertRule, Reason[]>> = {
    deploy_failed: ['deploy_failed', 'last_deploy_failed'],
    service_unhealthy: [
        'unhealthy',
        'crashed',
        'not_running',
        'waiting_for_storage',
    ],
    server_offline: ['server_down'],
};

/**
 * Alerts about something launchroom already fixed once the service is live
 * again (D167): a crash it restarted is a recovery story in Activity, not a
 * red chip beside "Live" for the alert's hour. The notification still went out.
 */
const HANDLED_WHEN: Partial<Record<App.Enums.Alerts.AlertRule, Reason[]>> = {
    service_crashed: ['live', 'running'],
};

export function secondarySignals(
    status: Reason,
    alerts: Alert[],
    actionNeeded: { count: number; href: string } | null,
): Signal[] {
    const rest: Signal[] = alerts.filter(
        (alert) =>
            !(SAID_BY_STATUS[alert.rule] ?? []).includes(status) &&
            !(HANDLED_WHEN[alert.rule] ?? []).includes(status) &&
            // Open vulnerabilities are what Action needed counts.
            !(actionNeeded && alert.rule === 'vulnerability'),
    );

    if (!actionNeeded || actionNeeded.count === 0) {
        return rest;
    }

    return [
        {
            severity: 'critical',
            label: securityUpdatesLabel(actionNeeded.count),
            title:
                actionNeeded.count > 1
                    ? `${actionNeeded.count} security updates for this service. Open them to see the fix.`
                    : 'A security update for this service. Open it to see the fix.',
            href: actionNeeded.href,
        },
        ...rest,
    ];
}

/** The one name for open Action needed findings (design-system §3.3 words). */
export function securityUpdatesLabel(count: number): string {
    return count === 1 ? '1 security update' : `${count} security updates`;
}

/** Failed deploys link the status to the deployment that says why. */
export function failedDeployment(status: App.Data.Canvas.NodeStatusData) {
    return (status.reason === 'deploy_failed' ||
        status.reason === 'last_deploy_failed') &&
        status.deploymentId
        ? status.deploymentId
        : null;
}
