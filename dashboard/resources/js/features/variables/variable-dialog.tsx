import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { store, update } from '@/routes/variables';
import { store as storeShared, usage } from '@/routes/variables/shared';
import { requestJson } from '@/lib/http';
import { suggestSecret } from './secrets';
import {
    KeyField,
    SecretField,
    ValueField,
    keyInvalid,
} from './variable-fields';

/** What the dialog reads of a row, a service's own or a shared one. */
type Row = Pick<
    App.Data.Variables.VariableRowData,
    | 'id'
    | 'key'
    | 'type'
    | 'value'
    | 'exposure'
    | 'exposureOverridden'
    | 'browserInlined'
    | 'targets'
>;
type Data = App.Data.Variables.ServiceVariablesData;

type Target = {
    environmentId: string | null;
    allPreviews: boolean;
    branchPattern: string | null;
};

const exposureWords: Record<App.Enums.VariableExposure, string> = {
    runtime: 'runtime only',
    build: 'build only',
    both: 'build and runtime',
};

/**
 * Add or edit a variable (docs/06 §3.1, §3.4, U32): key, value and a Secret
 * switch that follows the key's name until you touch it (`*_KEY`,
 * `*_SECRET`, `*_TOKEN`, passwords); environments and build availability
 * wait under More options. `projectWide` is for the project's shared
 * variables; a new one is switched on for this service unless you say no. Every edit is staged. Secret values are
 * write-only: editing a secret replaces its value only when a new one is
 * entered.
 */
export function VariableDialog({
    open,
    onOpenChange,
    data,
    variable,
    urls,
    onSaved,
    onPasteEnv,
    preset,
    projectWide = false,
}: {
    /** New variable prefilled from a link (`?add=NAME&value=`). */
    preset?: {
        key: string;
        value: string;
        buildTime?: boolean;
        type?: App.Enums.VariableType;
    };
    /** A shared variable of the project instead of this service's own. */
    projectWide?: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    data: Data;
    variable: Row | null;
    urls: { project: string; environment: string; service: string };
    onSaved: (message: string) => void;
    onPasteEnv: (text: string) => void;
}) {
    const editing = variable !== null;
    const isSecret = variable?.type === 'secret';
    const [key, setKey] = useState(variable?.key ?? preset?.key ?? '');
    // A preset value (a suggested fix, a missing-variable link) wins over
    // the stored one; an empty preset keeps it.
    const [value, setValue] = useState(
        preset?.value || (variable?.value ?? preset?.value ?? ''),
    );
    // A new variable's type follows its key until the switch is touched.
    const [chosenType, setType] = useState<App.Enums.VariableType | null>(
        variable?.type ?? preset?.type ?? null,
    );
    const type: App.Enums.VariableType =
        chosenType ?? (suggestSecret(key) ? 'secret' : 'config');
    const [exposure, setExposure] = useState<string>(
        preset?.buildTime
            ? 'both'
            : variable?.exposureOverridden
              ? variable.exposure
              : 'auto',
    );
    const [targets, setTargets] = useState<Target[]>(
        variable?.targets.length
            ? variable.targets.map((target) => ({
                  environmentId: target.environmentId,
                  allPreviews: target.allPreviews,
                  branchPattern: target.branchPattern,
              }))
            : [
                  {
                      environmentId: data.environmentId,
                      allPreviews: false,
                      branchPattern: null,
                  },
              ],
    );
    // A new shared variable is for this service first of all.
    const [useHere, setUseHere] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // A row shared by several environments: edit here only (split) or all.
    const shared =
        editing &&
        variable.targets.length > 1 &&
        variable.targets.some(
            (target) => target.environmentId === data.environmentId,
        );
    const [scope, setScope] = useState<'only' | 'all'>('only');
    const here =
        data.environments.find(
            (environment) => environment.id === data.environmentId,
        )?.name ?? 'this environment';

    // The server classifies keys (docs/06 §3.3); known for saved variables.
    const inlined =
        variable !== null && variable.browserInlined && key === variable.key;
    const previews = targets.find((target) => target.allPreviews);

    const toggleEnvironment = (id: string, checked: boolean) =>
        setTargets((current) =>
            checked
                ? [
                      ...current,
                      {
                          environmentId: id,
                          allPreviews: false,
                          branchPattern: null,
                      },
                  ]
                : current.filter((target) => target.environmentId !== id),
        );

    const togglePreviews = (checked: boolean) =>
        setTargets((current) =>
            checked
                ? [
                      ...current,
                      {
                          environmentId: null,
                          allPreviews: true,
                          branchPattern: null,
                      },
                  ]
                : current.filter((target) => !target.allPreviews),
        );

    // Open when a link asked for build time or the row already differs from the defaults.
    const [moreOpen, setMoreOpen] = useState(
        exposure !== 'auto' ||
            (variable !== null && variable.targets.length > 1),
    );
    const otherTargets = targets.filter(
        (target) => target.environmentId !== data.environmentId,
    ).length;
    const moreSummary = [
        otherTargets > 0 &&
            `${otherTargets} more ${otherTargets === 1 ? 'environment' : 'environments'}`,
        exposure !== 'auto' &&
            exposureWords[exposure as App.Enums.VariableExposure],
    ]
        .filter(Boolean)
        .join(', ');

    const submit = async () => {
        setBusy(true);
        setError(null);

        const payload: Record<string, unknown> =
            shared && scope === 'only'
                ? {
                      key,
                      type: inlined ? 'config' : type,
                      exposureOverride: exposure === 'auto' ? null : exposure,
                      onlyEnvironment: data.environmentId,
                  }
                : {
                      key,
                      type: inlined ? 'config' : type,
                      targets,
                      exposureOverride: exposure === 'auto' ? null : exposure,
                  };

        if (!editing || !isSecret || value !== '') {
            payload.value = value;
        }

        try {
            if (editing) {
                await requestJson(
                    'patch',
                    update({
                        project: urls.project,
                        environment: urls.environment,
                        variable: variable.id,
                    }).url,
                    payload,
                );
            } else if (projectWide) {
                const { id } = await requestJson<{ id: string }>(
                    'post',
                    storeShared({
                        project: urls.project,
                        environment: urls.environment,
                    }).url,
                    payload,
                );

                if (useHere) {
                    try {
                        await requestJson(
                            'put',
                            usage({ ...urls, variable: id }).url,
                            { used: true },
                        );
                    } catch (failure) {
                        // It exists now: adding it again would be refused.
                        toast.error(
                            `${key} isn’t used in ${data.serviceSlug} yet. ${failure instanceof Error ? failure.message : ''}`,
                        );
                    }
                }
            } else {
                await requestJson('post', store(urls).url, payload);
            }

            onSaved(
                editing
                    ? `${key} updated. It goes live when you apply.`
                    : `${key} added. It goes live when you apply.`,
            );
            onOpenChange(false);
        } catch (failure) {
            setError(
                failure instanceof Error
                    ? failure.message
                    : 'Could not save the variable.',
            );
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="sm:max-w-xl"
                onOpenAutoFocus={(event) => {
                    // The dialog would pick its first field over autoFocus.
                    if (editing) {
                        event.preventDefault();
                        document.getElementById('variable-value')?.focus();
                    }
                }}
            >
                <DialogTitle>
                    {editing
                        ? `Edit ${variable.key}`
                        : projectWide
                          ? 'Add shared variable'
                          : 'Add variable'}
                </DialogTitle>
                <DialogDescription>
                    {projectWide
                        ? editing
                            ? 'Changes in every service that uses it when you apply.'
                            : 'One value for several services of this project.'
                        : `${editing ? 'Changes in' : 'Added to'} ${here} when you apply.`}
                </DialogDescription>
                <form
                    className="flex flex-col gap-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void submit();
                    }}
                >
                    <KeyField
                        value={key}
                        onChange={setKey}
                        autoFocus={!editing}
                        helper={
                            projectWide
                                ? `Services can reference it as \${{shared.${key === '' ? 'KEY' : key}}}.`
                                : editing
                                  ? 'Your code reads the value under this name.'
                                  : 'Paste a whole .env file here to import it.'
                        }
                        onPasteEnv={
                            editing || projectWide
                                ? undefined
                                : (text) => {
                                      onOpenChange(false);
                                      onPasteEnv(text);
                                  }
                        }
                    />

                    <ValueField
                        value={value}
                        onChange={setValue}
                        keepsCurrent={isSecret}
                        scopes={
                            projectWide
                                ? data.scopes.filter(
                                      (item) => item.scope !== null,
                                  )
                                : data.scopes
                        }
                    />

                    <SecretField
                        name={key}
                        inlined={inlined}
                        checked={type === 'secret'}
                        onChange={(secret) =>
                            setType(secret ? 'secret' : 'config')
                        }
                    />

                    {projectWide && !editing && (
                        <div className="flex items-center justify-between gap-4 rounded-lg border px-3.5 py-3">
                            <div className="flex min-w-0 flex-col gap-0.5">
                                <Label htmlFor="variable-use-here">
                                    Use in {data.serviceSlug}
                                </Label>
                                <p
                                    id="variable-use-here-help"
                                    className="type-small text-muted-foreground"
                                >
                                    Other services switch it on under Shared
                                    variables.
                                </p>
                            </div>
                            <Switch
                                id="variable-use-here"
                                aria-describedby="variable-use-here-help"
                                checked={useHere}
                                onCheckedChange={setUseHere}
                            />
                        </div>
                    )}

                    {shared && (
                        <fieldset className="flex flex-col gap-2">
                            <legend className="mb-2 type-label">
                                Apply this edit to
                            </legend>
                            <label className="flex items-start gap-2 type-body">
                                <input
                                    type="radio"
                                    name="variable-scope"
                                    className="mt-1 accent-foreground"
                                    checked={scope === 'only'}
                                    onChange={() => setScope('only')}
                                />
                                <span className="flex flex-col">
                                    <span>{here} only</span>
                                    <span className="type-small text-muted-foreground">
                                        {here} gets its own row. The other
                                        environments keep this one.
                                    </span>
                                </span>
                            </label>
                            <label className="flex items-start gap-2 type-body">
                                <input
                                    type="radio"
                                    name="variable-scope"
                                    className="mt-1 accent-foreground"
                                    checked={scope === 'all'}
                                    onChange={() => setScope('all')}
                                />
                                <span className="flex flex-col">
                                    <span>Every environment of this row</span>
                                    <span className="type-small text-muted-foreground">
                                        {variable.targets
                                            .map((target) => target.label)
                                            .join(', ')}
                                    </span>
                                </span>
                            </label>
                        </fieldset>
                    )}

                    <Collapsible
                        open={moreOpen}
                        onOpenChange={setMoreOpen}
                        className="flex flex-col gap-4"
                    >
                        <CollapsibleTrigger className="group -mx-1 flex items-center gap-1.5 self-start rounded-md px-1 py-0.5 type-label text-muted-foreground transition-colors duration-fast hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                            <ChevronRight
                                aria-hidden="true"
                                className="size-3.5 transition-transform duration-fast group-data-[state=open]:rotate-90"
                            />
                            More options
                            {moreSummary && (
                                <span className="font-normal text-faint">
                                    {moreSummary}
                                </span>
                            )}
                        </CollapsibleTrigger>
                        <CollapsibleContent className="flex flex-col gap-5">
                            <fieldset
                                className="flex flex-col gap-2"
                                disabled={shared && scope === 'only'}
                            >
                                <legend className="mb-2 type-label">
                                    Environments
                                </legend>
                                {data.environments.map((environment) => (
                                    <label
                                        key={environment.id}
                                        className="flex items-center gap-2 type-body"
                                    >
                                        <Checkbox
                                            checked={targets.some(
                                                (target) =>
                                                    target.environmentId ===
                                                    environment.id,
                                            )}
                                            onCheckedChange={(checked) =>
                                                toggleEnvironment(
                                                    environment.id,
                                                    checked === true,
                                                )
                                            }
                                        />
                                        {environment.name}
                                    </label>
                                ))}
                                <label className="flex items-center gap-2 type-body">
                                    <Checkbox
                                        checked={previews !== undefined}
                                        onCheckedChange={(checked) =>
                                            togglePreviews(checked === true)
                                        }
                                    />
                                    All previews
                                </label>
                                {previews && (
                                    <Input
                                        aria-label="Only for preview branches matching"
                                        placeholder="Only branches matching, e.g. feature/*"
                                        className="h-8 type-mono-small"
                                        value={previews.branchPattern ?? ''}
                                        onChange={(event) =>
                                            setTargets((current) =>
                                                current.map((target) =>
                                                    target.allPreviews
                                                        ? {
                                                              ...target,
                                                              branchPattern:
                                                                  event.target
                                                                      .value ===
                                                                  ''
                                                                      ? null
                                                                      : event
                                                                            .target
                                                                            .value,
                                                          }
                                                        : target,
                                                ),
                                            )
                                        }
                                    />
                                )}
                            </fieldset>

                            <div className="flex flex-col gap-2">
                                <Label htmlFor="variable-exposure">
                                    Available at
                                </Label>
                                <Select
                                    value={exposure}
                                    onValueChange={setExposure}
                                >
                                    <SelectTrigger
                                        id="variable-exposure"
                                        className="sm:w-72"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="auto">
                                            {variable &&
                                            !variable.exposureOverridden
                                                ? `Automatic: ${exposureWords[variable.exposure]}`
                                                : 'Automatic'}
                                        </SelectItem>
                                        <SelectItem value="runtime">
                                            Runtime only
                                        </SelectItem>
                                        <SelectItem value="build">
                                            Build only
                                        </SelectItem>
                                        <SelectItem value="both">
                                            Build and runtime
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <p className="type-small text-muted-foreground">
                                    Choose Build and runtime if the build reads
                                    it. Changing a build-time value rebuilds the
                                    service.
                                </p>
                            </div>
                        </CollapsibleContent>
                    </Collapsible>

                    {error && (
                        <p role="alert" className="type-body text-status-error">
                            {error}
                        </p>
                    )}

                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={
                                busy ||
                                key === '' ||
                                keyInvalid(key) ||
                                targets.length === 0
                            }
                        >
                            {editing ? 'Save' : 'Add variable'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
