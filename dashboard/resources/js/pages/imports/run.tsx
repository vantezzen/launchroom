import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ChannelEvents } from '@/components/channel-events';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { StatusPill } from '@/components/status';
import { CancelImport } from '@/features/imports/cancel-import';
import { DoneSummary } from '@/features/imports/done-view';
import { NeedsYouList } from '@/features/imports/needs-you';
import type { Answer } from '@/features/imports/needs-you';
import { serverIps } from '@/features/imports/plan';
import {
    ProjectRunCard,
    ResumeRow,
    RunHero,
} from '@/features/imports/run-view';
import type { ItemActions } from '@/features/imports/run-view';
import { SourceLogo } from '@/features/imports/source-picker';
import { liveReload } from '@/lib/live-reload';
import { channelName } from '@/lib/realtime';
import { labelOf, vocabulary } from '@/lib/vocabulary';
import {
    answers as answersRoute,
    cutover,
    index as importsIndex,
    show,
} from '@/routes/imports';
import { retry, skip, upload } from '@/routes/imports/items';
import { index as projectsIndex } from '@/routes/projects';

type Props = App.Data.Imports.Pages.ImportRunPageData;

const RUN_STATE: Record<
    App.Enums.Imports.ImportRunStatus,
    App.Enums.StatusTone
> = {
    discovering: 'progress',
    planning: 'idle',
    running: 'progress',
    needs_you: 'warning',
    finished: 'active',
    finished_with_issues: 'warning',
    cancelled: 'idle',
};

/**
 * The import run (docs/notes 04 §5–6): its own page to leave and come back
 * to. While it runs: the hero count, what waits on the reader, one card per
 * project with its steps, data copies and domains, each failure with its
 * fix. Once it ends: the summary (never greener than its worst row) and
 * next steps on top, what happened below.
 */
export default function ImportRun({
    run,
    progress,
    projects,
    questions,
    servers,
    done,
}: Props) {
    const team = usePage().props.teams?.current?.id;
    const [busy, setBusy] = useState<string | null>(null);
    const ended = done !== null;
    const hasDomains = projects.some((project) => project.domains.length > 0);
    const cutoverHref = hasDomains ? cutover(run.id).url : undefined;
    const itemOptions = (id: string) => ({
        preserveScroll: true,
        onStart: () => setBusy(id),
        onFinish: () => setBusy(null),
    });
    const actions: ItemActions = {
        busy,
        onRetry: (item) =>
            router.post(retry([run.id, item.id]).url, {}, itemOptions(item.id)),
        onSkip: (item, confirmed) =>
            router.post(
                skip([run.id, item.id]).url,
                { confirmed },
                itemOptions(item.id),
            ),
        uploadUrl: (item) => upload([run.id, item.id]).url,
        onUploaded: () => router.reload({ only: ['projects', 'progress'] }),
    };
    const answer = (input: Answer) =>
        router.post(
            answersRoute(run.id).url,
            input,
            itemOptions(input.questionId),
        );
    const status =
        labelOf(vocabulary.Imports.ImportRunStatus, run.status) ?? run.status;

    return (
        <>
            <Head title={`Import from ${run.sourceLabel}`} />
            {team && (
                <ChannelEvents
                    channel={channelName('imports', team)}
                    event="import.changed"
                    pollMs={10_000}
                    onEvent={(payload) => {
                        if (payload !== null && payload.runId !== run.id) {
                            return;
                        }

                        liveReload([
                            'run',
                            'progress',
                            'projects',
                            'questions',
                            'done',
                        ]);

                        if (payload?.notice === 'needs_you') {
                            toast.warning(
                                `The import from ${run.sourceLabel} needs you`,
                            );
                        }
                    }}
                />
            )}
            {run.canCancel && <CancelImport runId={run.id} started />}

            <Page size="narrow" className="gap-8">
                <PageHeader
                    title={`Import from ${run.sourceLabel}`}
                    media={<SourceLogo kind={run.sourceKind} size={44} />}
                >
                    <StatusPill
                        state={RUN_STATE[run.status]}
                        label={status}
                        className="self-start"
                    />
                </PageHeader>

                {ended ? (
                    <DoneSummary
                        done={done}
                        source={run.sourceKind}
                        projects={projects.map((project) => ({
                            name: project.name,
                            href: project.href,
                        }))}
                        cutoverHref={cutoverHref}
                    />
                ) : (
                    <div className="flex flex-col gap-3">
                        <RunHero run={run} progress={progress} />
                        {progress.resumedAt && (
                            <ResumeRow at={progress.resumedAt} />
                        )}
                    </div>
                )}

                {questions.length > 0 && (
                    <NeedsYouList
                        questions={questions}
                        source={run.sourceKind}
                        onAnswer={answer}
                        busy={busy !== null}
                        serverIps={serverIps(servers)}
                    />
                )}

                <Section title={ended ? 'What happened' : 'Projects'}>
                    <ul className="flex flex-col gap-4">
                        {projects.map((project) => (
                            <li key={project.key}>
                                <ProjectRunCard
                                    project={project}
                                    actions={actions}
                                    cutoverHref={cutoverHref}
                                />
                            </li>
                        ))}
                    </ul>
                </Section>
            </Page>
        </>
    );
}

ImportRun.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'Imports', href: importsIndex() },
        {
            title: `Import from ${props.run.sourceLabel}`,
            href: show(props.run.id),
        },
    ],
});
