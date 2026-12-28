import type { ReactNode } from 'react';
import { Comparison } from '@/features/staged-changes/promote-comparison';

export const title = 'Compare & promote';

type Item = App.Data.Promotions.PromotionItem;
type ComparisonData = App.Data.Promotions.PromotionComparisonData;

const staging = { id: 'env_staging', name: 'staging', kind: 'persistent' };
const production = {
    id: 'env_production',
    name: 'production',
    kind: 'production',
};

function item(overrides: Partial<Item>): Item {
    return {
        path: 'services.web.field',
        type: 'field',
        kind: 'changed',
        promotion: 'structural',
        effect: 'restart',
        label: 'health check',
        serviceId: 'svc_web',
        key: null,
        before: null,
        after: null,
        base: null,
        conflict: false,
        selectable: true,
        selected: true,
        secret: false,
        needsValue: false,
        acceptsValue: false,
        canCopyValue: false,
        copyBlockedReason: null,
        warning: null,
        note: null,
        dependsOn: [],
        ...overrides,
    };
}

function comparison(overrides: Partial<ComparisonData>): ComparisonData {
    return {
        from: staging,
        to: production,
        environments: [staging, production],
        baseDescription: 'Compared with what both had at revision 12.',
        hasBase: true,
        items: [],
        services: [
            { id: 'svc_web', name: 'web', slug: 'web', kind: 'app' },
            {
                id: 'svc_worker',
                name: 'worker',
                slug: 'worker',
                kind: 'worker',
            },
        ],
        images: [],
        offered: 0,
        secretsMustDiffer: false,
        canPromote: true,
        targetHasStagedChanges: false,
        rolledBack: [],
        ...overrides,
    } as ComparisonData;
}

const fieldDiff = comparison({
    rolledBack: ['web in production'],
    items: [
        item({
            path: 'services.web.healthcheck',
            before: JSON.stringify({
                type: 'http',
                path: '/up',
                timeoutSeconds: 3,
            }),
            after: JSON.stringify({
                type: 'http',
                path: '/health',
                timeoutSeconds: 5,
            }),
        }),
        item({
            path: 'services.web.variables.GREETING',
            type: 'variable',
            kind: 'added',
            label: 'variable GREETING',
            key: 'GREETING',
            after: '"Hello"',
        }),
        item({
            path: 'services.web.variables.STRIPE_SECRET_KEY',
            type: 'variable',
            kind: 'added',
            label: 'variable STRIPE_SECRET_KEY',
            key: 'STRIPE_SECRET_KEY',
            secret: true,
            promotion: 'never',
            needsValue: true,
            acceptsValue: true,
            canCopyValue: true,
        }),
        item({
            path: 'services.worker.triggers',
            type: 'triggers',
            serviceId: 'svc_worker',
            label: 'deploy triggers',
            promotion: 'environment_specific',
            selected: false,
            conflict: true,
            effect: 'none',
            after: JSON.stringify({ branch: null, checksTimeoutMinutes: 30 }),
            before: JSON.stringify({
                branch: 'main',
                checksTimeoutMinutes: 30,
            }),
            base: JSON.stringify({ branch: 'dev', checksTimeoutMinutes: 30 }),
        }),
    ],
});

const onlySpecific = comparison({
    items: [
        item({
            path: 'services.web.replicas',
            label: 'replicas',
            promotion: 'environment_specific',
            selected: false,
            before: '3',
            after: '1',
        }),
    ],
});

const noRole = comparison({ ...fieldDiff, canPromote: false });

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <figure className="flex min-w-0 flex-col gap-2">
            <figcaption className="type-small text-muted-foreground">
                {label}
            </figcaption>
            {children}
        </figure>
    );
}

/**
 * U34 states: object values field by field (a conflict with every
 * environment's value), worded counters, the environment-specific
 * sentence, nothing to promote, and disabled actions with their reason.
 */
export default function W7PromoteStates() {
    const project = { id: 'prj_gallery' };

    return (
        <div className="flex flex-col gap-10">
            <Frame label="Field-level diff, a secret to fill in, a conflict">
                <Comparison
                    project={project}
                    comparison={fieldDiff}
                    canDeploy
                />
            </Frame>
            <Frame label="Only an environment-specific difference">
                <Comparison
                    project={project}
                    comparison={onlySpecific}
                    canDeploy
                />
            </Frame>
            <Frame label="Nothing to promote">
                <Comparison
                    project={project}
                    comparison={comparison({})}
                    canDeploy
                />
            </Frame>
            <Frame label="Viewer without the developer role">
                <Comparison
                    project={project}
                    comparison={noRole}
                    canDeploy={false}
                />
            </Frame>
        </div>
    );
}
