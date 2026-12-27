import type { ReactNode } from 'react';
import { MetaLine } from '@/components/patterns/meta-line';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { ChannelRow } from '@/features/alerts/channel-row';
import { RulesCard } from '@/features/alerts/rules-card';
import { BackupItemRow, ItemGroup } from '@/features/backups/item-row';
import { BackupsNeedsYou } from '@/features/backups/needs-you';
import { groupSummary } from '@/features/backups/overview-model';
import type { BackupItem } from '@/features/backups/page-types';
import { DeployHooksCard } from '@/features/deploy-hooks/deploy-hooks-card';
import { RoleChip, SignInFacts } from '@/features/team/member-facts';

/**
 * W9 (D124): team settings states of the UX sweep. Backups lead with
 * "Needs attention" and fold calm projects; notifications as presets with each
 * alert behind a disclosure, a channel's test answer and deploy news;
 * deploy hooks empty and in use; members with two-factor and last sign-in.
 * Sample data; buttons post nowhere.
 */

export const title = 'Team settings: backups, notifications, hooks, members';

const now = Date.now();
const ago = (seconds: number) => new Date(now - seconds * 1000).toISOString();
const days = (pattern: string) =>
    pattern.split('').map((c, index) => ({
        date: `2026-11-${String(index + 1).padStart(2, '0')}`,
        status: c === 'x' ? 'failed' : c === '.' ? 'ok' : 'none',
    }));

function item(patch: Partial<BackupItem>): BackupItem {
    return {
        id: 'database:sin_1',
        kind: 'database',
        name: 'postgres',
        serviceName: null,
        mountPath: null,
        engine: 'postgres',
        engineVersion: '18',
        projectName: 'shop',
        environmentName: 'production',
        environmentKind: 'production',
        serviceInstanceId: 'sin_1',
        volumeId: null,
        state: 'ok',
        lastSucceededAt: ago(3 * 3600),
        lastSizeBytes: 68_000_000,
        liveSizeBytes: null,
        nextRunAt: new Date(now + 9 * 3600 * 1000).toISOString(),
        lastError: null,
        days: days('............................'),
        schedule: {
            id: 'bks_1',
            cron: '14 3 * * *',
            cronDescription: 'Daily at 03:14 UTC',
            retentionSummary: '7 daily, 4 weekly, 3 monthly',
            enabled: true,
            sharedWithVolumes: 0,
            updateUrl: null,
            detail: null,
        },
        run: null,
        backUp: { url: '#', disabled: null },
        volumeBackup: null,
        restoreHref: null,
        historyHref: '#',
        storageRemoved: false,
        ...patch,
    } as BackupItem;
}

const items: BackupItem[] = [
    item({
        id: 'a',
        name: 'postgres',
        projectName: 'blog',
        state: 'failed',
        lastSucceededAt: null,
        lastError:
            'This database isn’t running, so there is nothing to back up. Deploy it first.',
        days: days('xxxxxx'),
    }),
    item({
        id: 'b',
        kind: 'volume',
        name: 'uploads',
        mountPath: '/listmonk/uploads',
        serviceName: 'listmonk',
        engine: null,
        projectName: 'newsletter',
        state: 'failed',
        lastError:
            'The backup was empty: the dump had 0 bytes, less than an empty database.',
    }),
    item({
        id: 'c',
        name: 'orders-db',
        projectName: 'shop',
        state: 'overdue',
        lastSucceededAt: ago(40 * 3600),
    }),
    item({
        id: 'd',
        name: 'cache',
        engine: 'valkey',
        projectName: 'storefront',
        state: 'waiting',
        lastSucceededAt: null,
        backUp: {
            url: null,
            disabled: {
                code: 'not_deployed',
                message: 'cache hasn’t been deployed yet.',
                fixLabel: 'Open cache',
                fixHref: '#',
            },
        },
    }),
];

const healthy = [
    item({ id: 'h1', name: 'postgres', projectName: 'p3exit' }),
    item({
        id: 'h2',
        kind: 'volume',
        name: 'data',
        mountPath: '/app/data',
        serviceName: 'node-hello',
        engine: null,
        projectName: 'p3exit',
        days: days('.......x.....x..............'),
    }),
];

const rules: App.Data.Alerts.AlertRuleData[] = (
    [
        [
            'deploy_failed',
            'A deploy fails or is rolled back',
            'services',
            true,
            true,
        ],
        [
            'service_unhealthy',
            'A service keeps crashing or fails its health check',
            'services',
            true,
            true,
        ],
        [
            'service_crashed',
            'A running service crashes',
            'services',
            false,
            false,
        ],
        ['server_offline', 'A server goes offline', 'servers', true, true],
        ['cpu_high', 'CPU stays high', 'servers', true, false],
        [
            'queue_backlog',
            'Background work falls behind',
            'servers',
            true,
            false,
        ],
        ['backup_failed', 'A backup fails', 'data', true, true],
    ] as const
).map(([rule, label, group, recommended, critical]) => ({
    rule,
    label,
    description: 'One line about when this alert starts.',
    group,
    enabled: recommended,
    threshold: rule === 'cpu_high' ? 90 : null,
    thresholdMin: rule === 'cpu_high' ? 10 : null,
    thresholdMax: rule === 'cpu_high' ? 100 : null,
    thresholdUnit: rule === 'cpu_high' ? '%' : null,
    duration: rule === 'cpu_high' ? 10 : null,
    durationMin: rule === 'cpu_high' ? 1 : null,
    durationMax: rule === 'cpu_high' ? 30 : null,
    lastFiredAt: rule === 'server_offline' ? ago(7200) : null,
    lastFiredTitle: rule === 'server_offline' ? 'small-1g is offline' : null,
    recommended,
    critical,
    thresholdDefault: rule === 'cpu_high' ? 90 : null,
    durationDefault: rule === 'cpu_high' ? 10 : null,
    forInstanceOwner: rule === 'queue_backlog',
}));

const channel = (
    patch: Partial<App.Data.Alerts.AlertChannelData>,
): App.Data.Alerts.AlertChannelData => ({
    id: 'ach_1',
    kind: 'slack',
    name: 'Slack',
    hint: 'hooks.slack.com/…X7Qa',
    recipients: [],
    enabled: true,
    minSeverity: 'warning',
    lastDeliveryAt: ago(7200),
    lastDeliveryOk: true,
    lastError: null,
    canManage: true,
    fallback: false,
    allowPrivateHosts: false,
    events: [],
    ...patch,
});

const hooks: App.Data.Api.DeployHookData[] = [
    {
        id: 'dhk_1',
        name: 'Contentful',
        hint: 'lr_hook_…a1b2',
        projectName: 'blog',
        environmentName: 'production',
        serviceName: 'web',
        createdBy: 'Mara Lindqvist',
        lastUsedAt: ago(900),
        lastUsedIp: '203.0.113.7',
        createdAt: ago(86_400 * 12),
    },
];

const member = (
    patch: Partial<App.Data.Teams.MemberData>,
): App.Data.Teams.MemberData => ({
    id: 'mem_1',
    name: 'Mara Lindqvist',
    email: 'mara@acme.com',
    role: 'owner',
    isCurrentUser: false,
    canEdit: true,
    canRemove: true,
    grants: [],
    grantable: [],
    twoFactor: true,
    lastSignedInAt: ago(3 * 3600),
    ...patch,
});

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-small text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

function MemberRow({ data }: { data: App.Data.Teams.MemberData }) {
    return (
        <SettingsRow
            media={
                <Avatar className="size-9">
                    <AvatarFallback className="bg-hover type-label text-muted-foreground">
                        {data.name.slice(0, 2).toUpperCase()}
                    </AvatarFallback>
                </Avatar>
            }
            label={data.name}
            description={
                <MetaLine>
                    <span className="truncate">{data.email}</span>
                    <SignInFacts member={data} />
                </MetaLine>
            }
            className="py-3.5"
            inline
        >
            <RoleChip role={data.role} />
        </SettingsRow>
    );
}

export default function W9SettingsStates() {
    return (
        <div className="flex flex-col gap-10">
            <State label="Backups: what needs attention first (4 of 31), the worst first">
                <BackupsNeedsYou
                    items={[...items, ...healthy]}
                    total={31}
                    ok={27}
                />
            </State>
            <State label="Backups: a calm project folded to one line, one open with its rows">
                <div className="overflow-hidden rounded-xl border bg-card shadow-card">
                    <ItemGroup
                        title="p3exit"
                        summary={groupSummary(healthy)}
                        defaultOpen={false}
                    >
                        {healthy.map((entry) => (
                            <BackupItemRow key={entry.id} item={entry} />
                        ))}
                    </ItemGroup>
                    <ItemGroup
                        title="p3exit (open)"
                        summary={groupSummary(healthy)}
                    >
                        {healthy.map((entry) => (
                            <BackupItemRow key={entry.id} item={entry} />
                        ))}
                    </ItemGroup>
                </div>
            </State>
            <State label="Notifications: presets first, each alert behind a disclosure">
                <RulesCard rules={rules} canManage />
            </State>
            <State label="Channels: a test that arrived, one that didn’t, deploy news on">
                <SettingsCard title="Channels">
                    <ChannelRow
                        channel={channel({ events: ['live', 'preview_ready'] })}
                        testResult={{
                            channel: 'ach_1',
                            ok: true,
                            message:
                                'Sent. Check the Slack channel this webhook posts to.',
                        }}
                    />
                    <ChannelRow
                        channel={channel({
                            id: 'ach_2',
                            kind: 'webhook',
                            name: 'Webhook',
                            hint: 'hooks.example.com/…9f2c',
                        })}
                        testResult={{
                            channel: 'ach_2',
                            ok: false,
                            message:
                                'The address answered 404: the webhook was probably deleted.',
                        }}
                    />
                </SettingsCard>
            </State>
            <State label="Deploy hooks: in use, and empty for a viewer">
                <DeployHooksCard hooks={hooks} targets={[]} canManage />
                <DeployHooksCard hooks={[]} targets={[]} canManage={false} />
            </State>
            <State label="Members: two-factor and last sign-in, for owners and admins">
                <SettingsCard title="Acme">
                    <MemberRow data={member({})} />
                    <MemberRow
                        data={member({
                            id: 'mem_2',
                            name: 'Jonas Berg',
                            email: 'jonas@acme.com',
                            role: 'developer',
                            twoFactor: false,
                            lastSignedInAt: null,
                        })}
                    />
                </SettingsCard>
            </State>
        </div>
    );
}
