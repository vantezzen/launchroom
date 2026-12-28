import { Clock, Plus, Repeat, X } from 'lucide-react';
import { useState } from 'react';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { Section } from '@/components/patterns/section';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { ProcessFields } from '@/features/add-service/process-fields';
import {
    isProcessComplete,
    newProcess,
    suggestedSchedule,
} from '@/features/add-service/process-value';
import type { ProcessValue } from '@/features/add-service/process-value';
import { AppSelect } from './app-select';
import { ROW, ROWS } from './check-layout';
import type { ProcessDraft } from './repository-draft';
import { RowIcon, SwitchRow } from './switch-row';

type Target = { id: string; name: string; framework: string | null };

/** A worker the code suggests. */
export type FoundProcess = {
    app: string;
    name: string;
    command: string;
    run: boolean;
};

const KIND = { worker: 'Worker', cron: 'Cron job' };

/**
 * Workers and cron jobs that run an app's image (docs/08 §13.3): the ones
 * found in the code with a switch, and Add on the fields of the canvas' Add
 * sheet.
 */
export function BackgroundSection({
    found,
    added,
    apps,
    reading,
    wasRead,
    onToggle,
    onAdd,
    onRemove,
}: {
    found: FoundProcess[];
    added: ProcessDraft[];
    apps: Target[];
    reading: boolean;
    /** Whether anything looked at the code. */
    wasRead: boolean;
    onToggle: (process: FoundProcess, run: boolean) => void;
    onAdd: (app: string, value: ProcessValue) => void;
    onRemove: (id: number) => void;
}) {
    const [adding, setAdding] = useState(false);
    const several = apps.length > 1;
    const appName = (id: string) =>
        several ? `${apps.find((app) => app.id === id)?.name ?? ''}: ` : '';
    const none = found.length === 0 && added.length === 0;
    const add = (
        <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => setAdding(true)}
        >
            <Plus aria-hidden="true" />
            Add
            <span className="sr-only">a worker or cron job</span>
        </Button>
    );

    return (
        <Section
            title={none ? undefined : 'Workers and cron jobs'}
            aria-label="Workers and cron jobs"
            actions={!none && add}
        >
            <div className={ROWS}>
                {found.map((process) => (
                    <SwitchRow
                        key={`${process.app} ${process.name}`}
                        media={
                            <RowIcon>
                                <Repeat />
                            </RowIcon>
                        }
                        title={process.name}
                        line={
                            <>
                                {appName(process.app)}
                                <code className="type-mono-small">
                                    {process.command}
                                </code>
                            </>
                        }
                        checked={process.run}
                        onChange={(run) => onToggle(process, run)}
                    />
                ))}
                {added.map((process) => (
                    <SwitchRow
                        key={process.id}
                        media={
                            <RowIcon>
                                {process.kind === 'cron' ? (
                                    <Clock />
                                ) : (
                                    <Repeat />
                                )}
                            </RowIcon>
                        }
                        title={process.name}
                        line={
                            <>
                                {appName(process.app)}
                                {KIND[process.kind]}{' '}
                                <code className="type-mono-small">
                                    {process.command}
                                </code>
                            </>
                        }
                        checked
                        onChange={() => onRemove(process.id)}
                        action={
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                aria-label={`Remove ${process.name}`}
                                onClick={() => onRemove(process.id)}
                            >
                                <X aria-hidden="true" />
                            </Button>
                        }
                    />
                ))}
                {none && (
                    <div className={ROW}>
                        <RowIcon>
                            <Clock />
                        </RowIcon>
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span className="type-label">
                                Workers and cron jobs
                            </span>
                            <span className="type-small text-muted-foreground">
                                {reading
                                    ? 'Reading the code'
                                    : wasRead
                                      ? 'None found in the code'
                                      : 'None added'}
                            </span>
                        </span>
                        {add}
                    </div>
                )}
            </div>
            <Dialog open={adding} onOpenChange={setAdding}>
                <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
                    <DialogTitle>Add background work</DialogTitle>
                    <DialogDescription className="sr-only">
                        It runs the app’s code with its variables.
                    </DialogDescription>
                    <AddProcessForm
                        apps={apps}
                        onAdd={(app, value) => {
                            onAdd(app, value);
                            setAdding(false);
                        }}
                    />
                </DialogContent>
            </Dialog>
        </Section>
    );
}

/** The tile already says "Runs on a schedule", so a cron job starts with one. */
function startProcess(kind: ProcessValue['kind'], command = ''): ProcessValue {
    const process = { ...newProcess(kind), command };

    return process.kind === 'cron'
        ? { ...process, schedule: suggestedSchedule(command) }
        : process;
}

function AddProcessForm({
    apps,
    onAdd,
}: {
    apps: Target[];
    onAdd: (app: string, value: ProcessValue) => void;
}) {
    const [app, setApp] = useState(apps[0]?.id ?? '');
    const [value, setValue] = useState<ProcessValue>(() =>
        startProcess('cron'),
    );

    return (
        <form
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();

                if (isProcessComplete(value)) {
                    onAdd(app, value);
                }
            }}
        >
            <ChoiceTiles<ProcessValue['kind']>
                label="Kind"
                value={value.kind}
                columns={2}
                onChange={(kind) =>
                    setValue((current) => startProcess(kind, current.command))
                }
                options={[
                    {
                        value: 'cron',
                        label: 'Cron job',
                        description: 'Runs on a schedule',
                        media: <Clock aria-hidden="true" />,
                    },
                    {
                        value: 'worker',
                        label: 'Worker',
                        description: 'Runs all the time',
                        media: <Repeat aria-hidden="true" />,
                    },
                ]}
            />
            <ProcessFields
                id="new-process"
                value={value}
                onChange={setValue}
                framework={apps.find((item) => item.id === app)?.framework}
            >
                {apps.length > 1 && (
                    <AppSelect
                        id="new-process-app"
                        apps={apps}
                        value={app}
                        onChange={setApp}
                    />
                )}
            </ProcessFields>
            <DialogFooter className="gap-2">
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button type="submit" disabled={!isProcessComplete(value)}>
                    {value.kind === 'cron' ? 'Add cron job' : 'Add worker'}
                </Button>
            </DialogFooter>
        </form>
    );
}
