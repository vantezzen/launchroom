import type { ReactNode } from 'react';
import { TrafficEmptyState } from '@/features/analytics/traffic-empty-state';
import { vocabulary } from '@/lib/vocabulary';

/**
 * The empty Traffic view (D109) with sample data, for review and screenshots. Buttons act on sample ids only.
 */

type Readiness = App.Data.Analytics.TrafficReadinessData;

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="flex flex-col gap-6 rounded-xl border bg-background p-6">
                {children}
            </div>
        </div>
    );
}

function blocker(
    name: string,
    reason: App.Enums.NodeStatusReason,
    over: Partial<App.Data.Canvas.NodeStatusData> = {},
    project = 'shop',
): App.Data.Analytics.TrafficBlockerData {
    const word = vocabulary.NodeStatusReason[reason];

    return {
        serviceId: `svc_gallery_${project}_${name}`,
        name,
        logo: name === 'api' ? 'node' : 'nextjs',
        projectId: 'prj_gallery',
        projectName: project,
        environmentId: 'env_gallery',
        environmentName: 'production',
        status: {
            state: word.tone,
            reason,
            label: word.label,
            since: new Date(Date.now() - 3 * 3600_000).toISOString(),
            deploymentId: 'dpl_gallery',
            detail: null,
            cause: null,
            remedy: null,
            storageId: null,
            ...over,
        },
    };
}

const readiness = (over: Partial<Readiness>): Readiness => ({
    reason: 'waiting',
    address: null,
    publicServices: [],
    notServing: [],
    moreNotServing: 0,
    ...over,
});

export function AnalyticsEmptyStates() {
    return (
        <div className="grid gap-8">
            <Frame label="Nothing serves, one fix (may deploy)">
                <TrafficEmptyState
                    readiness={readiness({
                        reason: 'not_serving',
                        publicServices: ['svc_gallery_shop_web'],
                        notServing: [
                            blocker('web', 'stopped', { remedy: 'start' }),
                        ],
                    })}
                    service={null}
                    where="production"
                    range="24h"
                    canFix
                />
            </Frame>
            <Frame label="Nothing serves, several causes">
                <TrafficEmptyState
                    readiness={readiness({
                        reason: 'not_serving',
                        notServing: [
                            blocker('api', 'crashed', {
                                cause: 'ran out of memory',
                                remedy: 'restart',
                            }),
                            blocker('web', 'deploy_failed', {
                                remedy: 'retry_deploy',
                            }),
                        ],
                    })}
                    service={null}
                    where="production"
                    range="24h"
                    canFix
                />
            </Frame>
            <Frame label="Team Analytics: links instead of fixes">
                <TrafficEmptyState
                    readiness={readiness({
                        reason: 'not_serving',
                        notServing: [
                            blocker('web', 'stopped', { remedy: 'start' }),
                            blocker(
                                'web',
                                'server_down',
                                { cause: 'fra-1 is offline' },
                                'blog',
                            ),
                        ],
                        moreNotServing: 2,
                    })}
                    service={null}
                    where="production"
                    range="7d"
                    canFix={false}
                    showProject
                />
            </Frame>
            <Frame label="No address">
                <TrafficEmptyState
                    readiness={readiness({ reason: 'no_address' })}
                    service={null}
                    where="production"
                    range="24h"
                    canFix
                />
            </Frame>
            <Frame label="Waiting for the first request">
                <TrafficEmptyState
                    readiness={readiness({
                        address: 'web-production.shop.203-0-113-7.sslip.io',
                    })}
                    service={null}
                    where="production"
                    range="24h"
                    canFix
                />
            </Frame>
        </div>
    );
}
