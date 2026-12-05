import { useQueryClient } from '@tanstack/react-query';
import { Lock } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { suggestSecret } from '@/features/new-project/env-example';
import { stagedChangesKey } from '@/features/staged-changes/use-staged-changes';
import { requestJson } from '@/lib/http';
import { plural } from '@/lib/format';
import { store } from '@/routes/variables';
import type { ServiceRoute } from './links';
import { serviceVariablesKey } from './links';
import { commonDrafts } from './unset-summary';

/**
 * "Add the common ones" (U20): one field per common setting the code reads,
 * prefilled where a value works for most setups. Only filled fields are
 * added, so an empty one keeps the default in your code. Each is staged
 * like any variable (secret by name), for this environment.
 */
export function CommonVariablesDialog({
    open,
    onOpenChange,
    route,
    common,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    route: ServiceRoute;
    common: App.Data.Canvas.CommonVariableData[];
}) {
    const queryClient = useQueryClient();
    const [values, setValues] = useState(() => commonDrafts(common));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const filled = common.filter((item) => values[item.key]?.trim() !== '');
    const [project, environment, service] = route;

    const submit = async () => {
        setBusy(true);
        setError(null);
        const added: string[] = [];

        try {
            for (const item of filled) {
                await requestJson(
                    'post',
                    store({ project, environment, service }).url,
                    {
                        key: item.key,
                        value: values[item.key],
                        type: suggestSecret(item.key) ? 'secret' : 'config',
                        targets: [
                            {
                                environmentId: environment,
                                allPreviews: false,
                                branchPattern: null,
                            },
                        ],
                    },
                );
                added.push(item.key);
            }

            toast.success(
                `${plural(added.length, 'setting')} added. They go live when you apply.`,
            );
            onOpenChange(false);
        } catch (failure) {
            setError(
                `${added.length > 0 ? `${added.join(', ')} added. ` : ''}${
                    failure instanceof Error
                        ? failure.message
                        : 'Could not add the settings.'
                }`,
            );
        } finally {
            setBusy(false);
            void queryClient.invalidateQueries({
                queryKey: serviceVariablesKey(environment, service),
            });
            void queryClient.invalidateQueries({
                queryKey: stagedChangesKey(environment),
            });
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogTitle>Add common settings</DialogTitle>
                <DialogDescription>
                    Fill in the ones you use. Empty fields are skipped, so your
                    code keeps its default.
                </DialogDescription>
                <form
                    className="flex flex-col gap-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void submit();
                    }}
                >
                    <div className="-mx-1 flex max-h-[55vh] flex-col gap-3 overflow-y-auto px-1 py-0.5">
                        {common.map((item) => {
                            const secret = suggestSecret(item.key);
                            const id = `common-${item.key}`;

                            return (
                                <div
                                    key={item.key}
                                    className="grid gap-1.5 sm:grid-cols-[minmax(0,13rem)_minmax(0,1fr)] sm:items-center sm:gap-3"
                                >
                                    <label
                                        htmlFor={id}
                                        className="flex min-w-0 items-center gap-1.5"
                                    >
                                        <span className="truncate type-mono">
                                            {item.key}
                                        </span>
                                        {secret && (
                                            <span className="inline-flex shrink-0 items-center gap-1 type-small text-muted-foreground">
                                                <Lock
                                                    aria-hidden="true"
                                                    className="size-3"
                                                />
                                                Secret
                                            </span>
                                        )}
                                    </label>
                                    <Input
                                        id={id}
                                        value={values[item.key] ?? ''}
                                        type={secret ? 'password' : 'text'}
                                        autoComplete="off"
                                        spellCheck={false}
                                        placeholder={
                                            item.hasDefault
                                                ? 'Default from your code'
                                                : 'Not set'
                                        }
                                        className="type-mono"
                                        onChange={(event) =>
                                            setValues((current) => ({
                                                ...current,
                                                [item.key]: event.target.value,
                                            }))
                                        }
                                    />
                                </div>
                            );
                        })}
                    </div>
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
                            disabled={busy || filled.length === 0}
                        >
                            {busy && <Spinner />}
                            {filled.length === 0
                                ? 'Add settings'
                                : `Add ${plural(filled.length, 'setting')}`}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
