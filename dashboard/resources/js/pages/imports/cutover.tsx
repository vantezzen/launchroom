import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ChannelEvents } from '@/components/channel-events';
import { Callout } from '@/components/patterns/callout';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import {
    CopyLatestList,
    CutoverHints,
    DomainCutoverCard,
    useCutoverChecks,
} from '@/features/imports/cutover-view';
import { SetUpDnsBulk } from '@/features/domains/set-up-dns';
import { sourceLabel } from '@/features/imports/sources';
import { liveReload } from '@/lib/live-reload';
import { channelName } from '@/lib/realtime';
import { cutover, index as importsIndex, show } from '@/routes/imports';
import { check, copyLatest } from '@/routes/imports/items';
import { index as projectsIndex } from '@/routes/projects';

type Props = App.Data.Imports.Pages.ImportCutoverPageData;

/**
 * Switch domains (docs/25, docs/notes 04 §8): per hostname who serves it
 * now, a check on the launchroom address, the records and a live wait
 * until DNS points here. The last data copy sits above, because it comes
 * right before the switch. With a Cloudflare connection, Set up DNS writes
 * the records after one confirm (D156).
 */
export default function ImportCutover({
    run,
    domains,
    databases,
    lowerTtlHint,
    hints,
}: Props) {
    const team = usePage().props.teams?.current?.id;
    const [checked, setChecked] = useCutoverChecks();
    const [checking, setChecking] = useState<string | null>(null);
    const live = domains.filter((domain) => domain.state === 'live').length;
    // Domains whose zone the team's Cloudflare token can edit: one plan, one confirm (D156).
    const dnsReady = domains.flatMap((domain) =>
        domain.dnsSetup === 'ready' &&
        domain.state !== 'live' &&
        domain.domainId !== null
            ? [domain.domainId]
            : [],
    );
    // In sentences the platform's name reads better than the account label.
    const platform = sourceLabel(run.sourceKind);

    return (
        <>
            <Head title="Switch domains" />
            {team && (
                <ChannelEvents
                    channel={channelName('imports', team)}
                    event="import.changed"
                    pollMs={20_000}
                    onEvent={(payload) => {
                        if (payload === null || payload.runId === run.id) {
                            liveReload([
                                'domains',
                                'databases',
                                'lowerTtlHint',
                                'hints',
                            ]);
                        }
                    }}
                />
            )}
            <Page size="narrow" className="gap-10">
                <PageHeader
                    title="Switch domains"
                    description={
                        domains.length === 0
                            ? undefined
                            : live === domains.length
                              ? `launchroom serves all ${domains.length} domains.`
                              : `${live} of ${domains.length} domains served by launchroom`
                    }
                />

                {lowerTtlHint && (
                    <Callout title="Lower the TTL a day ahead">
                        Set the records' TTL to 5 minutes the day before you
                        switch, so the change shows within minutes.
                    </Callout>
                )}

                {databases.length > 0 && (
                    <Section
                        title="Latest data"
                        description={`Copy what changed on ${platform} since the import, right before you switch.`}
                    >
                        <CutoverHints hints={hints} />
                        <CopyLatestList
                            databases={databases}
                            sourceLabel={platform}
                            onCopy={(database) =>
                                router.post(
                                    copyLatest([run.id, database.itemId]).url,
                                    { sourceStopped: true },
                                    { preserveScroll: true },
                                )
                            }
                        />
                    </Section>
                )}

                <Section
                    title="Domains"
                    actions={
                        dnsReady.length > 0 && (
                            <SetUpDnsBulk domainIds={dnsReady} />
                        )
                    }
                >
                    {domains.length === 0 ? (
                        <p className="type-body text-muted-foreground">
                            This import brought no custom domains. Each app
                            answers on its launchroom address.
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-4">
                            {domains.map((domain) => (
                                <li key={domain.itemId}>
                                    <DomainCutoverCard
                                        domain={domain}
                                        source={run.sourceKind}
                                        sourceLabel={platform}
                                        checked={checked.has(domain.itemId)}
                                        onChecked={(on) =>
                                            setChecked(domain.itemId, on)
                                        }
                                        checking={checking === domain.itemId}
                                        onCheckNow={() =>
                                            router.post(
                                                check([run.id, domain.itemId])
                                                    .url,
                                                {},
                                                {
                                                    preserveScroll: true,
                                                    onStart: () =>
                                                        setChecking(
                                                            domain.itemId,
                                                        ),
                                                    onFinish: () =>
                                                        setChecking(null),
                                                },
                                            )
                                        }
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            </Page>
        </>
    );
}

ImportCutover.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'Imports', href: importsIndex() },
        {
            title: `Import from ${props.run.sourceLabel}`,
            href: show(props.run.id),
        },
        { title: 'Switch domains', href: cutover(props.run.id) },
    ],
});
