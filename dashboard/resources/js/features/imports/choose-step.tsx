import { TimeRangeSelect } from '@/components/charts/time-range-select';
import { CountSentence } from '@/components/patterns/count-sentence';
import { Button } from '@/components/ui/button';
import { plural } from '@/lib/format';
import { SourceProjectCard } from './source-project-card';
import type { SourceProject } from './inventory';

type Choices = App.Data.Imports.ImportChoices;

/** The primary's words: "Review 3 projects", "Review everything". */
export function chooseLabel(
    projects: SourceProject[],
    choices: Choices,
): string {
    if (choices.everything || choices.projects.length === projects.length) {
        return projects.length === 1
            ? 'Review the project'
            : 'Review everything';
    }

    return `Review ${plural(choices.projects.length, 'project')}`;
}

/**
 * Step 3, Choose (docs/notes 04 §3): what was found as one sentence with
 * counts, Everything / Choose projects, then a card per source project.
 * Everything is the default (most installs move one or two servers' worth);
 * choosing turns the cards into checkboxes with rows to leave things out.
 */
export function ChooseStep({
    projects,
    counts,
    questions,
    choices,
    onChange,
}: {
    projects: SourceProject[];
    counts: App.Data.Imports.Pages.ImportCountsData;
    /** The plan's questions, shown on the rows they belong to. */
    questions: App.Data.Imports.NeedsYouQuestion[];
    choices: Choices;
    onChange: (choices: Choices) => void;
}) {
    const choosing = !choices.everything;
    const all = projects.map((project) => project.ref);
    const toggle = (list: string[], ref: string, on: boolean) =>
        on
            ? [...new Set([...list, ref])]
            : list.filter((entry) => entry !== ref);

    if (projects.length === 0) {
        return (
            <div className="flex flex-col items-center gap-1 rounded-xl bg-recessed px-6 py-10 text-center">
                <p className="type-heading">Nothing to import yet</p>
                <p className="max-w-[52ch] type-body text-muted-foreground">
                    This account has no projects launchroom can read. Check that
                    the token belongs to the account or workspace that holds
                    them.
                </p>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-5">
            <CountSentence
                as="h3"
                lead="Found"
                parts={[
                    { count: counts.projects, one: 'project' },
                    { count: counts.apps, one: 'app' },
                    { count: counts.databases, one: 'database' },
                    { count: counts.domains, one: 'domain' },
                ]}
                className="text-[18px] leading-7"
            />

            <div className="flex flex-wrap items-center justify-between gap-3">
                <TimeRangeSelect
                    label="What to import"
                    value={choosing ? 'choose' : 'everything'}
                    onChange={(value) =>
                        onChange({
                            ...choices,
                            everything: value === 'everything',
                            projects:
                                value === 'choose' &&
                                choices.projects.length === 0
                                    ? all
                                    : choices.projects,
                        })
                    }
                    options={[
                        { value: 'everything', label: 'Everything' },
                        { value: 'choose', label: 'Choose projects' },
                    ]}
                />
                {choosing && (
                    <div className="flex items-center gap-1">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                onChange({ ...choices, projects: all })
                            }
                        >
                            Select all
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                onChange({ ...choices, projects: [] })
                            }
                        >
                            Select none
                        </Button>
                    </div>
                )}
            </div>

            <ul className="flex flex-col gap-3">
                {projects.map((project) => (
                    <li key={project.ref}>
                        <SourceProjectCard
                            name={project.name}
                            items={project.items}
                            environments={project.environments}
                            questions={questions}
                            selectable={choosing}
                            selected={
                                !choosing ||
                                choices.projects.includes(project.ref)
                            }
                            onSelectedChange={(on) =>
                                onChange({
                                    ...choices,
                                    projects: toggle(
                                        choices.projects,
                                        project.ref,
                                        on,
                                    ),
                                })
                            }
                            leftOut={choices.leaveOut}
                            onLeaveOut={(ref, out) =>
                                onChange({
                                    ...choices,
                                    leaveOut: toggle(
                                        choices.leaveOut,
                                        ref,
                                        out,
                                    ),
                                })
                            }
                            importAgain={choices.importAgain.includes(
                                project.ref,
                            )}
                            onImportAgain={(again) =>
                                onChange({
                                    ...choices,
                                    importAgain: toggle(
                                        choices.importAgain,
                                        project.ref,
                                        again,
                                    ),
                                })
                            }
                        />
                    </li>
                ))}
            </ul>
        </div>
    );
}
