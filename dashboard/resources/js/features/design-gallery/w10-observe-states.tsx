import type { ReactNode } from 'react';
import { ErrorTile } from '@/features/analytics/error-tile';
import { TrafficReport } from '@/features/analytics/project-analytics';
import { TRACE_FIXTURES } from '@/features/request-trace/fixtures';
import {
    TraceFindForm,
    TraceFindResult,
} from '@/features/request-trace/trace-find';
import { TracePasteForm } from '@/features/request-trace/trace-paste';
import { NextSteps, TracePathCard } from '@/features/request-trace/trace-view';

export const title = 'Analytics and rays (W10)';

type Analytics = App.Data.Analytics.AnalyticsData;

const hours = Array.from({ length: 24 }, (_, i) =>
    new Date(Date.UTC(2026, 10, 22, i)).toISOString(),
);
const wave = (scale: number, offset = 0) =>
    hours.map((_, i) =>
        Math.max(0, Math.round(scale * (1 + Math.sin((i + offset) / 3)))),
    );

function analytics(over: Partial<Analytics> = {}): Analytics {
    const ok = wave(60);
    const s4 = wave(3, 2);
    const s5 = wave(1, 5);

    return {
        range: '24h',
        bucketSeconds: 3600,
        timestamps: hours,
        status2xx: ok,
        status3xx: wave(4, 1),
        status4xx: s4,
        status5xx: s5,
        statusOther: hours.map(() => 0),
        totals: {
            requests: 1712,
            status2xx: 1430,
            status3xx: 96,
            status4xx: 72,
            status5xx: 22,
            errorRatePct: 1.29,
            previousRequests: 1490,
            previousErrorRatePct: 0.4,
            blocked: 92,
            previousBlocked: 30,
        },
        servers: [],
        services: [],
        paths: [
            {
                path: '/',
                requests: 620,
                status4xx: 0,
                status5xx: 0,
                blocked: 0,
            },
            {
                path: '/checkout',
                requests: 210,
                status4xx: 4,
                status5xx: 18,
                blocked: 12,
            },
            {
                path: '/api/orders/:id',
                requests: 160,
                status4xx: 31,
                status5xx: 4,
                blocked: 0,
            },
            {
                path: '/admin.php',
                requests: 3,
                status4xx: 2,
                status5xx: 1,
                blocked: 0,
            },
        ],
        pathRequests: 1100,
        referrers: [{ host: 'news.ycombinator.com', requests: 80 }],
        referrerRequests: 90,
        agents: { browsers: 900, bots: 180, other: 20 },
        serversWithoutPaths: [],
        blocked: wave(2, 4),
        deploys: [],
        ...over,
    };
}

const quiet = analytics({
    status2xx: hours.map((_, i) => (i === 20 ? 3 : i === 22 ? 1 : 0)),
    status3xx: hours.map(() => 0),
    status4xx: hours.map(() => 0),
    status5xx: hours.map((_, i) => (i === 21 ? 1 : 0)),
    blocked: hours.map(() => 0),
    totals: {
        requests: 5,
        status2xx: 4,
        status3xx: 0,
        status4xx: 0,
        status5xx: 1,
        errorRatePct: null,
        previousRequests: 2,
        previousErrorRatePct: null,
        blocked: 0,
        previousBlocked: null,
    },
    paths: [
        { path: '/', requests: 4, status4xx: 0, status5xx: 0, blocked: 0 },
        {
            path: '/api/hello',
            requests: 1,
            status4xx: 0,
            status5xx: 1,
            blocked: 0,
        },
    ],
    pathRequests: 5,
    referrers: [],
    referrerRequests: 0,
    agents: { browsers: 5, bots: 0, other: 0 },
});

const service: App.Data.Security.SecurityServiceRefData = {
    id: 'svc_web',
    name: 'web',
    logo: 'nextjs',
    kind: 'app',
    projectId: 'prj_shop',
    projectName: 'shop',
    environmentId: 'env_prod',
    environmentName: 'production',
    href: '#',
};

const find: App.Data.Traces.TraceFindData = {
    address: 'shop.example.com/checkout',
    host: 'shop.example.com',
    path: '/checkout',
    service,
    from: '2026-11-22T13:55:00+00:00',
    to: '2026-11-22T14:05:00+00:00',
    around: true,
    logsHref: '#',
    firewall: [
        {
            at: '2026-11-22T14:02:11.204Z',
            action: 'blocked',
            method: 'POST',
            path: '/checkout',
            requestId: '3f1c9a2e-8b7d-4e6f-a5b4-c3d2e1f00a1b',
            logsHref: '#',
        },
        {
            at: '2026-11-22T13:58:40.019Z',
            action: 'detected',
            method: 'GET',
            path: '/checkout/:id',
            requestId: '9a0b1c2d-3e4f-4a5b-8c6d-7e8f9a0b1c2d',
            logsHref: '#',
        },
    ],
    command: "curl -sI 'https://shop.example.com/checkout'",
};

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <figure className="flex min-w-0 flex-col gap-3">
            <figcaption className="type-label text-muted-foreground">
                {label}
            </figcaption>
            {children}
        </figure>
    );
}

/** /dev/design#w10-observe: the minimum-sample rule, path tables, the ray paste and find pages, next steps. */
export default function W10ObserveStates() {
    return (
        <div className="flex flex-col gap-12">
            <State label="Error tiles: enough requests, too few, none">
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <ErrorTile
                        label="Server errors"
                        errors={22}
                        requests={1712}
                        delta={{ label: '+223%', tone: 'bad' }}
                        what="answered with an error by your apps"
                    />
                    <ErrorTile
                        label="Server errors"
                        errors={1}
                        requests={5}
                        what="answered with an error by your apps"
                    />
                    <ErrorTile
                        label="Client errors"
                        errors={0}
                        requests={1}
                        what="not found, not allowed and similar"
                    />
                </div>
            </State>

            <State label="Traffic with enough requests (Firewall link, word headers, small paths as counts)">
                <TrafficReport
                    data={analytics()}
                    times={hours.map((t) => Date.parse(t))}
                    range="24h"
                    unit="hour"
                    showServices={false}
                    services={[]}
                    onPickService={() => {}}
                    securityHref="#"
                    errorsHref="#"
                    drill={() => []}
                />
            </State>

            <State label="Traffic with 5 requests: too few to compare">
                <TrafficReport
                    data={quiet}
                    times={hours.map((t) => Date.parse(t))}
                    range="24h"
                    unit="hour"
                    showServices={false}
                    services={[]}
                    onPickService={() => {}}
                    securityHref="#"
                    errorsHref="#"
                    drill={() => []}
                />
            </State>

            <State label="Paste a ray, with its hint">
                <div className="max-w-xl rounded-xl border bg-card p-5 shadow-card">
                    <TracePasteForm />
                </div>
            </State>

            <State label="Find a recent request: form and answer">
                <div className="flex max-w-2xl flex-col gap-4">
                    <div className="rounded-xl border bg-card p-5 shadow-card">
                        <TraceFindForm
                            initialUrl="shop.example.com/checkout"
                            initialAt="2026-11-22T14:00:00Z"
                        />
                    </div>
                    <TraceFindResult
                        find={find}
                        input="shop.example.com/checkout"
                    />
                </div>
            </State>

            <State label="Find: nothing blocked in the last hour">
                <div className="max-w-2xl">
                    <TraceFindResult
                        find={{ ...find, around: false, firewall: [] }}
                        input="shop.example.com/checkout"
                    />
                </div>
            </State>

            <State label="Find: not one of your addresses, and not an address">
                <div className="flex max-w-2xl flex-col gap-4">
                    <TraceFindResult
                        find={{
                            ...find,
                            host: 'shop.exmaple.com',
                            service: null,
                            logsHref: null,
                            firewall: [],
                            command:
                                "curl -sI 'https://shop.exmaple.com/checkout'",
                        }}
                        input="shop.exmaple.com/checkout"
                    />
                    <TraceFindResult find={null} input="/checkout" />
                </div>
            </State>

            <State label="Ray of an unhealthy service: time to first byte and what to do next">
                <div className="flex flex-col gap-8">
                    <TracePathCard trace={TRACE_FIXTURES.unhealthy} />
                    <NextSteps trace={TRACE_FIXTURES.unhealthy} />
                </div>
            </State>
        </div>
    );
}
