import type { RequestTrace } from './trace-model';

export type NextStep = {
    key: string;
    title: string;
    /** One sentence: why this is the next thing to look at. */
    line: string;
    href: string;
};

/** A tab of the service's panel, from the service's panel link. */
function panelTab(href: string, tab: App.Enums.ServicePanelTab): string {
    const [path, query] = href.split('?');

    return `${path.replace(/\/$/, '')}/${tab}${query ? `?${query}` : ''}`;
}

/**
 * What to do after reading a ray (docs/23 §7): the one or two places that
 * explain what happened, by where the request ended. Empty for a request
 * that went fine, and for the firewall's outcomes (the page's own
 * actions, Open firewall and Allow requests like this, cover those).
 */
export function nextSteps(trace: RequestTrace): NextStep[] {
    const service = trace.service;

    if (!service || trace.origin === 'firewall') {
        return [];
    }

    const name = service.name;
    const why = panelTab(service.href, 'deployments');
    const open: NextStep = {
        key: 'open',
        title: `Open ${name}`,
        line: 'Its status, deployments and settings.',
        href: service.href,
    };

    if (trace.origin === 'upstream_failure') {
        const line =
            trace.failure === 'no_healthy_upstream'
                ? `${name} fails its health check, so it gets no requests until it passes.`
                : trace.failure === 'refused'
                  ? `Nothing answered on ${name}’s port: it may have crashed or listen on another port.`
                  : trace.failure === 'timeout'
                    ? `${name} took too long to answer. Its logs show what it was doing.`
                    : `The connection to ${name} broke before it answered.`;

        return [
            {
                key: 'why',
                title:
                    trace.failure === 'no_healthy_upstream'
                        ? `See why ${name} is unhealthy`
                        : `See why ${name} isn’t answering`,
                line,
                href: why,
            },
            open,
        ];
    }

    if (trace.origin === 'stopped') {
        return [
            {
                key: 'start',
                title: `Start ${name}`,
                line: `${name} is stopped, so visitors get an error page.`,
                href: service.href,
            },
        ];
    }

    if (trace.origin === 'app' && trace.status >= 500) {
        return [
            {
                key: 'deploys',
                title: `${name}’s recent deploys`,
                line: 'The app answered with a server error. A recent deploy is a common cause.',
                href: why,
            },
            open,
        ];
    }

    return [];
}
