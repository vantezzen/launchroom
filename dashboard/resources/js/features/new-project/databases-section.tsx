import { Database, Plus } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { Section } from '@/components/patterns/section';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { EngineTiles } from '@/features/add-service/engine-tiles';
import { listNames } from '@/lib/format';
import { ROW, ROWS } from './check-layout';
import type { DatabaseChoice } from './database-choice';
import { RowIcon, SwitchRow } from './switch-row';

type Engine = App.Data.Canvas.DatabaseEngineOptionData;
type Target = { id: string; name: string };

/**
 * The databases created with the project (docs/08 §13.3): the ones the code
 * asks for, switched on, and Add for another engine on the tiles of the
 * canvas' Add sheet.
 */
export function DatabasesSection({
    engines,
    databases,
    onChange,
    apps,
    recommended,
    empty,
    emptyLine,
    warning,
}: {
    engines: Engine[];
    databases: DatabaseChoice[];
    onChange: (databases: DatabaseChoice[]) => void;
    /** The apps a database can connect to. */
    apps: Target[];
    recommended: string[];
    empty: string;
    emptyLine?: string;
    /** An app that loses its data without one. */
    warning?: string | null;
}) {
    const [adding, setAdding] = useState(false);
    const missing = engines.filter(
        (engine) => !databases.some((item) => item.engine === engine.engine),
    );
    const add = missing.length > 0 && (
        <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => setAdding(true)}
        >
            <Plus aria-hidden="true" />
            Add
            <span className="sr-only">a database</span>
        </Button>
    );

    return (
        <Section title="Databases" actions={databases.length > 0 && add}>
            <div className={ROWS}>
                {databases.map((item) => {
                    const label =
                        engines.find((engine) => engine.engine === item.engine)
                            ?.label ?? item.engine;
                    const connected = apps
                        .filter((app) => item.connectTo.includes(app.id))
                        .map((app) => app.name);

                    return (
                        <SwitchRow
                            key={item.engine}
                            media={
                                <Logo kind={item.engine} size={32} decorative />
                            }
                            title={label}
                            line={
                                apps.length > 1
                                    ? connected.length > 0
                                        ? `Connects to ${listNames(connected)}`
                                        : 'Not connected to an app'
                                    : (item.reason ?? 'Added here')
                            }
                            checked={item.selected}
                            onChange={(selected) =>
                                onChange(
                                    // One added here has nothing to come back for.
                                    !selected && item.reason === null
                                        ? databases.filter(
                                              (other) => other !== item,
                                          )
                                        : databases.map((other) =>
                                              other === item
                                                  ? { ...item, selected }
                                                  : other,
                                          ),
                                )
                            }
                        />
                    );
                })}
                {databases.length === 0 && (
                    <div className={ROW}>
                        <RowIcon>
                            <Database />
                        </RowIcon>
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span className="type-label">{empty}</span>
                            {emptyLine && (
                                <span className="type-small text-muted-foreground">
                                    {emptyLine}
                                </span>
                            )}
                        </span>
                        {add}
                    </div>
                )}
                {warning && (
                    <p className="flex items-start gap-2 px-4 py-3 type-small">
                        <span className="flex h-4 shrink-0 items-center">
                            <StatusIcon state="warning" />
                        </span>
                        {warning}
                    </p>
                )}
            </div>
            <AddDatabaseDialog
                open={adding}
                onOpenChange={setAdding}
                engines={missing}
                apps={apps}
                recommended={recommended}
                onAdd={(engine, connectTo) =>
                    onChange([
                        ...databases,
                        { engine, reason: null, connectTo, selected: true },
                    ])
                }
            />
        </Section>
    );
}

function AddDatabaseDialog({
    open,
    onOpenChange,
    engines,
    apps,
    recommended,
    onAdd,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    engines: Engine[];
    apps: Target[];
    recommended: string[];
    onAdd: (engine: App.Enums.DatabaseEngine, connectTo: string[]) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-xl">
                <DialogTitle>Add a database</DialogTitle>
                <DialogDescription className="sr-only">
                    It is created with the project and connected to its app.
                </DialogDescription>
                <AddDatabaseForm
                    engines={engines}
                    apps={apps}
                    recommended={recommended}
                    onAdd={(engine, connectTo) => {
                        onAdd(engine, connectTo);
                        onOpenChange(false);
                    }}
                />
            </DialogContent>
        </Dialog>
    );
}

function AddDatabaseForm({
    engines,
    apps,
    recommended,
    onAdd,
}: {
    engines: Engine[];
    apps: Target[];
    recommended: string[];
    onAdd: (engine: App.Enums.DatabaseEngine, connectTo: string[]) => void;
}) {
    const [picked, setPicked] = useState<Engine | null>(
        engines.find((engine) => recommended.includes(engine.engine)) ??
            engines[0] ??
            null,
    );
    const [connectTo, setConnectTo] = useState(apps.map((app) => app.id));

    return (
        <form
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();

                if (picked) {
                    onAdd(picked.engine, connectTo);
                }
            }}
        >
            <EngineTiles
                engines={engines}
                value={picked?.engine ?? null}
                onChange={setPicked}
                recommended={recommended}
            />
            {apps.length > 1 && (
                <fieldset className="flex flex-col gap-2.5">
                    <legend className="mb-2.5 type-label">Connect to</legend>
                    {apps.map((app) => (
                        <label
                            key={app.id}
                            className="flex items-center gap-2 type-body"
                        >
                            <Checkbox
                                checked={connectTo.includes(app.id)}
                                onCheckedChange={(checked) =>
                                    setConnectTo((current) =>
                                        checked === true
                                            ? [...current, app.id]
                                            : current.filter(
                                                  (id) => id !== app.id,
                                              ),
                                    )
                                }
                            />
                            {app.name}
                        </label>
                    ))}
                </fieldset>
            )}
            <DialogFooter className="gap-2">
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button type="submit" disabled={picked === null}>
                    {picked ? `Add ${picked.label}` : 'Add database'}
                </Button>
            </DialogFooter>
        </form>
    );
}
