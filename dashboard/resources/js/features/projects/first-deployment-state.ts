type FirstDeployment = App.Data.LiveMoment.FirstDeploymentData;

/** The progress card someone closed, per environment and browser tab. */
const closedKey = (environment: string) =>
    `launchroom:first-deployment-closed:${environment}`;

export function progressClosed(environment: string): boolean {
    try {
        return sessionStorage.getItem(closedKey(environment)) !== null;
    } catch {
        return false;
    }
}

export function rememberProgressClosed(
    environment: string,
    closed: boolean,
): void {
    try {
        if (closed) {
            sessionStorage.setItem(closedKey(environment), '1');
        } else {
            sessionStorage.removeItem(closedKey(environment));
        }
    } catch {
        // Private windows without storage: it shows again after a reload.
    }
}

/** "Step 2 of 4": the step that runs, or the next one. */
export function stepPosition(steps: FirstDeployment['steps']): string {
    const done = steps.filter(
        (step) => step.status === 'succeeded' || step.status === 'skipped',
    ).length;

    return `Step ${Math.min(done + 1, steps.length)} of ${steps.length}`;
}

/** What another service of the first deployment is doing. */
export function serviceState(
    service: App.Data.LiveMoment.FirstDeploymentServiceData,
): string {
    switch (service.state) {
        case 'live':
            return 'Live';
        case 'failed':
            return 'Failed';
        default:
            return service.step ?? 'Waiting';
    }
}
