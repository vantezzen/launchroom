import { Head, router, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import { ChannelEvents } from '@/components/channel-events';
import { Page } from '@/components/patterns/page';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { ChooseStep, chooseLabel } from '@/features/imports/choose-step';
import { CancelImport } from '@/features/imports/cancel-import';
import { ImportWizard } from '@/features/imports/import-wizard';
import type { Answer } from '@/features/imports/needs-you';
import { serverIps } from '@/features/imports/plan';
import {
    consequenceLine,
    ReviewFooter,
    ReviewStep,
} from '@/features/imports/review-step';
import { toast } from 'sonner';
import { liveReload } from '@/lib/live-reload';
import { plural } from '@/lib/format';
import { channelName } from '@/lib/realtime';
import {
    answers as answersRoute,
    choices as choicesRoute,
    create,
    index as importsIndex,
    show,
    start as startRoute,
} from '@/routes/imports';
import { index as projectsIndex } from '@/routes/projects';

type Props = App.Data.Imports.Pages.ImportPlanPageData;

/**
 * Steps 4 and 5, Choose and Review (`?step=choose|review`). Every change
 * saves at once and the server plans again, so the counts, the canvases
 * and Needs input always show what Start import will do.
 */
export default function ImportPlan(props: Props) {
    const { run, step, projects, counts, plan, choices, stats } = props;
    const team = usePage().props.teams?.current?.id;
    const [saving, setSaving] = useState(false);
    const [starting, setStarting] = useState(false);
    // Checkboxes answer at once; the server's plan replaces the draft.
    const [draft, setDraft] = useState(choices);
    const [seen, setSeen] = useState(choices);

    if (choices !== seen) {
        setSeen(choices);
        setDraft(choices);
    }

    const go = (next: 'choose' | 'review') =>
        router.get(
            show(run.id, { query: { step: next } }).url,
            {},
            { preserveScroll: false },
        );
    const save = (next: App.Data.Imports.ImportChoices) => {
        setDraft(next);
        router.put(
            choicesRoute(run.id).url,
            {
                everything: next.everything,
                projects: next.projects,
                leaveOut: next.leaveOut,
                importAgain: next.importAgain,
                names: next.names,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
            },
        );
    };
    const answer = (input: Answer) =>
        router.post(answersRoute(run.id).url, input, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            // A refused answer ("still isn't reachable") is said where it was given.
            onError: (errors) => {
                const message = Object.values(errors)[0];

                if (message) {
                    toast.error(message);
                }
            },
        });
    const startImport = () =>
        router.post(
            startRoute(run.id).url,
            {},
            {
                onStart: () => setStarting(true),
                onFinish: () => setStarting(false),
            },
        );
    const nothingChosen = !draft.everything && draft.projects.length === 0;
    const summaries = {
        source: run.sourceLabel,
        connect: run.account ? `Connected as ${run.account}` : 'Connected',
        read: `${plural(counts.projects, 'project')}, ${plural(counts.apps, 'app')}, ${plural(counts.databases, 'database')}`,
        choose: draft.everything
            ? 'Everything'
            : plural(draft.projects.length, 'project'),
    };

    return (
        <>
            <Head title={`Import from ${run.sourceLabel}`} />
            {team && (
                <ChannelEvents
                    channel={channelName('imports', team)}
                    event="import.changed"
                    pollMs={30_000}
                    onEvent={(payload) => {
                        if (payload !== null && payload.runId === run.id) {
                            liveReload(['run']);
                        }
                    }}
                />
            )}
            {run.canCancel && <CancelImport runId={run.id} />}
            <Page size="narrow" className="gap-8">
                <ImportWizard
                    step={step}
                    source={run.sourceKind}
                    summaries={summaries}
                    onStepSelect={(target) => {
                        if (target === 'choose') {
                            go('choose');
                        } else if (
                            target === 'source' ||
                            target === 'connect'
                        ) {
                            router.get(
                                create(
                                    target === 'connect'
                                        ? { query: { source: run.sourceKind } }
                                        : {},
                                ).url,
                            );
                        }
                    }}
                    footer={
                        step === 'choose' ? (
                            <ReasonHint
                                align="end"
                                reason={
                                    nothingChosen
                                        ? 'Choose at least one project.'
                                        : null
                                }
                            >
                                <Button
                                    onClick={() => go('review')}
                                    disabled={nothingChosen || saving}
                                >
                                    {chooseLabel(projects, draft)}
                                    <ArrowRight aria-hidden="true" />
                                </Button>
                            </ReasonHint>
                        ) : (
                            <ReviewFooter
                                consequence={consequenceLine(
                                    plan,
                                    stats,
                                    run.sourceKind,
                                )}
                                onBack={() => go('choose')}
                                blocked={
                                    props.canStart ? null : props.startBlocked
                                }
                                action={
                                    <Button
                                        onClick={startImport}
                                        disabled={
                                            !props.canStart ||
                                            starting ||
                                            saving
                                        }
                                    >
                                        {starting && <Spinner />}
                                        Start import
                                    </Button>
                                }
                            />
                        )
                    }
                >
                    {step === 'choose' ? (
                        <ChooseStep
                            projects={projects}
                            counts={counts}
                            questions={plan.questions}
                            choices={draft}
                            onChange={save}
                        />
                    ) : (
                        <ReviewStep
                            plan={plan}
                            stats={stats}
                            previews={props.previews}
                            projects={projects}
                            source={run.sourceKind}
                            onAnswer={answer}
                            answering={saving}
                            repositories={props.repositories}
                            serverIps={serverIps(props.servers)}
                        />
                    )}
                </ImportWizard>
                {props.warnings.length > 0 && step === 'choose' && (
                    <ul className="flex flex-col gap-1.5 type-small text-muted-foreground">
                        {props.warnings.map((warning) => (
                            <li key={warning}>{warning}</li>
                        ))}
                    </ul>
                )}
            </Page>
        </>
    );
}

ImportPlan.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'Imports', href: importsIndex() },
        {
            title: `Import from ${props.run.sourceLabel}`,
            href: show(props.run.id),
        },
    ],
});
