import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useState } from 'react';
import { schedulePoll } from '@/hooks/use-live-props';
import domainRoutes from '@/routes/projects/domains';

/** How often a domain whose setup is on screen checks its DNS. */
export const AUTO_CHECK_MS = 20_000;
/** About five minutes of checks, then the background check takes over. */
export const AUTO_CHECKS = 15;
/** The background check of domains that don't point here yet (launchroom:domains:verify). */
export const BACKGROUND_CHECK_MINUTES = 5;

type Route = [project: string, environment: string, service: string];

/**
 * Checks a custom domain's DNS while its setup is on screen (quiet: no
 * toast per check): at once when the last answer is older than the
 * interval, then every 20 s for about five minutes. `nextAt` is when the
 * next automatic check runs, for the countdown under the records.
 */
export function useDnsCheck(
    domain:
        | Pick<App.Data.Canvas.DomainData, 'id' | 'kind' | 'verification'>
        | undefined,
    route: Route,
    enabled: boolean,
) {
    const [checking, setChecking] = useState(false);
    const [checks, setChecks] = useState(0);
    const [nextAt, setNextAt] = useState<number | null>(null);
    const id = domain?.id;
    const done = domain?.verification?.status === 'ok';
    const live =
        enabled &&
        id !== undefined &&
        domain?.kind === 'custom' &&
        !done &&
        checks < AUTO_CHECKS;
    const [project, environment, service] = route;

    const check = (quiet: boolean) => {
        if (!id) {
            return;
        }

        setChecking(true);
        router.post(
            domainRoutes.verify(
                { project, environment, service, domain: id },
                quiet ? { query: { quiet: 1 } } : undefined,
            ).url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                only: ['panel', 'flash'],
                onFinish: () => setChecking(false),
            },
        );
    };

    const autoCheck = useEffectEvent(() => {
        setChecks((count) => count + 1);
        setNextAt(Date.now() + AUTO_CHECK_MS);
        check(true);
    });
    const stale = useEffectEvent(
        () =>
            !domain?.verification ||
            Date.now() - new Date(domain.verification.checkedAt).getTime() >=
                AUTO_CHECK_MS,
    );

    useEffect(() => {
        if (!live) {
            setNextAt(null);

            return;
        }

        // An old answer on screen would contradict "checking": ask now.
        if (stale()) {
            autoCheck();
        } else {
            setNextAt(Date.now() + AUTO_CHECK_MS);
        }

        return schedulePoll(autoCheck, AUTO_CHECK_MS);
    }, [live, id]);

    return {
        checking,
        live,
        nextAt: live ? nextAt : null,
        check: () => check(true),
    };
}
