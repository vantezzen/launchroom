import { useQueryClient } from '@tanstack/react-query';
import { Globe, Plus, X } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import InputError from '@/components/input-error';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { stagedChangesKey } from '@/features/staged-changes/use-staged-changes';
import { requestJson } from '@/lib/http';
import { store } from '@/routes/variables';
import { limits } from '@/types/grammar.generated';
import { pathProblem } from './cron-request';
import type { RequestDraft } from './cron-request';
import { IconTile } from './section';
import type { SettingsContext } from './settings-context';

const METHODS: App.Enums.CronRequestMethod[] = ['GET', 'POST'];

/**
 * "Request a path" (D139): the path and method each run requests on the
 * cron's app, at its private address and port on the environment network,
 * and the headers it sends. "Send CRON_SECRET" is Vercel's convention: the
 * app checks `Authorization: Bearer <CRON_SECRET>`; when the app has no
 * such variable, one click adds a generated one to it (a staged change).
 */
export function RequestCard({
    context,
    value,
    onChange,
    error,
}: {
    context: SettingsContext;
    value: RequestDraft;
    onChange: (next: Partial<RequestDraft>) => void;
    error: (key: string) => string | undefined;
}) {
    const { canUpdate } = context;
    const app = context.settings.cronApp;
    const problem = pathProblem(value.path);

    return (
        <SettingsCard setting="schedule-request" title="Request">
            <SettingsRow
                setting="schedule-request-path"
                label="Path"
                description={`The path and query on ${app?.name ?? 'the app'}, such as /api/cron/cleanup. It goes to the app’s own port, never through its domains.`}
                htmlFor="schedule-request-path"
                align="start"
            >
                <div className="flex w-full flex-col gap-1.5 sm:w-80">
                    <div className="flex gap-2">
                        <Select
                            value={value.method}
                            disabled={!canUpdate}
                            onValueChange={(method) =>
                                onChange({
                                    method: method as App.Enums.CronRequestMethod,
                                })
                            }
                        >
                            <SelectTrigger
                                className="w-24 shrink-0"
                                aria-label="Method"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {METHODS.map((method) => (
                                    <SelectItem key={method} value={method}>
                                        {method}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Input
                            id="schedule-request-path"
                            value={value.path}
                            disabled={!canUpdate}
                            spellCheck={false}
                            autoComplete="off"
                            aria-invalid={problem !== null}
                            className="font-mono text-[14px]"
                            onChange={(event) =>
                                onChange({ path: event.target.value })
                            }
                        />
                    </div>
                    <InputError message={problem ?? error('path')} />
                </div>
            </SettingsRow>

            <SettingsRow
                setting="schedule-request-secret"
                label="Send CRON_SECRET"
                description={
                    <CronSecretHint
                        context={context}
                        enabled={value.cronSecret}
                    />
                }
                htmlFor="schedule-request-secret"
            >
                <Switch
                    id="schedule-request-secret"
                    checked={value.cronSecret}
                    disabled={!canUpdate}
                    onCheckedChange={(cronSecret) => onChange({ cronSecret })}
                />
            </SettingsRow>

            <HeadersEditor
                headers={value.headers}
                disabled={!canUpdate}
                max={limits.cronRequestHeaders - (value.cronSecret ? 1 : 0)}
                onChange={(headers) => onChange({ headers })}
                error={error}
            />
        </SettingsCard>
    );
}

/** What the switch sends, and the missing variable when the app has none. */
function CronSecretHint({
    context,
    enabled,
}: {
    context: SettingsContext;
    enabled: boolean;
}) {
    const app = context.settings.cronApp;
    const queryClient = useQueryClient();
    const [busy, setBusy] = useState(false);
    const [added, setAdded] = useState(false);
    const [project, environment] = context.route;

    const add = async () => {
        if (!app) {
            return;
        }

        setBusy(true);

        try {
            await requestJson(
                'post',
                store({ project, environment, service: app.serviceId }).url,
                {
                    key: 'CRON_SECRET',
                    value: '${{ secret(32) }}',
                    type: 'secret',
                    targets: [
                        {
                            environmentId: environment,
                            allPreviews: false,
                            branchPattern: null,
                        },
                    ],
                },
            );
            setAdded(true);
            toast.success(
                `CRON_SECRET added to ${app.name}. It goes live when you apply.`,
            );
            void queryClient.invalidateQueries({
                queryKey: stagedChangesKey(environment),
            });
        } catch (failure) {
            toast.error(
                failure instanceof Error
                    ? failure.message
                    : 'Could not add CRON_SECRET.',
            );
        } finally {
            setBusy(false);
        }
    };

    const base =
        'Sends the CRON_SECRET variable as Authorization: Bearer, so the app can check that a request comes from its cron.';

    if (!enabled || !app || app.hasCronSecret || added) {
        return base;
    }

    return (
        <span className="flex flex-col items-start gap-2">
            <span>{base}</span>
            <span className="text-foreground">
                {app.name} has no CRON_SECRET yet, so the header would be empty.
            </span>
            {context.canUpdate && (
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={busy}
                    onClick={() => void add()}
                >
                    Add a generated CRON_SECRET to {app.name}
                </Button>
            )}
        </span>
    );
}

function HeadersEditor({
    headers,
    disabled,
    max,
    onChange,
    error,
}: {
    headers: App.Data.Services.CronRequestHeader[];
    disabled: boolean;
    max: number;
    onChange: (headers: App.Data.Services.CronRequestHeader[]) => void;
    error: (key: string) => string | undefined;
}) {
    const set = (index: number, next: App.Data.Services.CronRequestHeader) =>
        onChange(headers.map((header, i) => (i === index ? next : header)));

    return (
        <SettingsBody className="flex flex-col gap-3 border-t">
            <div className="flex items-start gap-3">
                <IconTile>
                    <Globe />
                </IconTile>
                <div className="flex min-w-0 flex-col gap-0.5">
                    <p className="type-label">Headers</p>
                    <p className="type-small text-muted-foreground">
                        Sent with every request. Use {'${NAME}'} for the cron’s
                        variables, such as {'${API_KEY}'}, and keep secrets in
                        variables.
                    </p>
                </div>
            </div>
            {headers.length > 0 && (
                <ul className="flex flex-col gap-2">
                    {headers.map((header, index) => (
                        <li key={index} className="flex flex-col gap-1">
                            <div className="flex gap-2">
                                <Input
                                    aria-label={`Header ${index + 1} name`}
                                    placeholder="X-Cron-Key"
                                    value={header.name}
                                    disabled={disabled}
                                    spellCheck={false}
                                    autoComplete="off"
                                    className="w-40 shrink-0 font-mono text-[14px]"
                                    onChange={(event) =>
                                        set(index, {
                                            ...header,
                                            name: event.target.value,
                                        })
                                    }
                                />
                                <Input
                                    aria-label={`Header ${index + 1} value`}
                                    placeholder="${API_KEY}"
                                    value={header.value}
                                    disabled={disabled}
                                    spellCheck={false}
                                    autoComplete="off"
                                    className="min-w-0 flex-1 font-mono text-[14px]"
                                    onChange={(event) =>
                                        set(index, {
                                            ...header,
                                            value: event.target.value,
                                        })
                                    }
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={`Remove header ${index + 1}`}
                                    disabled={disabled}
                                    onClick={() =>
                                        onChange(
                                            headers.filter(
                                                (_, i) => i !== index,
                                            ),
                                        )
                                    }
                                >
                                    <X />
                                </Button>
                            </div>
                            <InputError
                                message={
                                    error(`headers.${index}.name`) ??
                                    error(`headers.${index}.value`)
                                }
                            />
                        </li>
                    ))}
                </ul>
            )}
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={disabled || headers.length >= max}
                    onClick={() =>
                        onChange([...headers, { name: '', value: '' }])
                    }
                >
                    <Plus />
                    Add header
                </Button>
            </div>
            <InputError message={error('headers')} />
        </SettingsBody>
    );
}
