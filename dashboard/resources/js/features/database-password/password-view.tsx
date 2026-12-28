import { KeyRound, RotateCcw } from 'lucide-react';
import { TimeAgo } from '@/components/time-ago';
import { SettingsCard } from '@/components/settings/settings-card';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export type DatabasePassword = App.Data.Databases.DatabasePasswordData;
type Run = App.Data.Databases.DatabasePasswordRunData;
type RestartState = App.Enums.Databases.PasswordRestartState;

const RESTART: Record<RestartState, { label: string; tone: StatusState }> = {
    waiting: { label: 'Waiting', tone: 'idle' },
    restarting: { label: 'Restarting', tone: 'progress' },
    done: { label: 'Restarted', tone: 'active' },
    failed: { label: 'Failed', tone: 'failed' },
};

export function isWorking(run: Run | null): boolean {
    return (
        run !== null &&
        ['changing', 'restarting', 'finishing'].includes(run.status)
    );
}

function heading(run: Run): { label: string; tone: StatusState } {
    switch (run.status) {
        case 'succeeded':
            return { label: 'Password changed', tone: 'active' };
        case 'put_back':
            return { label: 'The old password is back', tone: 'active' };
        case 'failed':
            return { label: 'The password wasn’t changed', tone: 'failed' };
        case 'attention':
            return {
                label: run.restoring
                    ? 'Putting the old password back stopped'
                    : 'Changing the password stopped',
                tone: 'warning',
            };
        default:
            return {
                label: run.restoring
                    ? 'Putting the old password back'
                    : 'Changing the password',
                tone: 'progress',
            };
    }
}

/**
 * The Password card of a managed database (D180, docs/08 §16): what the
 * newest change does right now, and the way out when it stopped.
 */
export function PasswordView({
    data,
    busy,
    onChange,
    onContinue,
}: {
    data: DatabasePassword;
    busy: boolean;
    onChange: () => void;
    onContinue: (putBack: boolean) => void;
}) {
    const run = data.run;
    const working = isWorking(run);
    const stopped = run?.status === 'attention';
    const state = run === null ? null : heading(run);

    return (
        <SettingsCard
            setting="password"
            title="Password"
            description={`${data.key} of ${data.serviceName} in ${data.environmentName}.`}
        >
            {run !== null && state !== null && (
                <div className="flex flex-col gap-3 px-5 py-4">
                    <div className="flex items-center justify-between gap-4">
                        <Status state={state.tone} label={state.label} />
                        {run.finishedAt !== null && (
                            <span className="type-small text-muted-foreground">
                                <TimeAgo value={run.finishedAt} />
                            </span>
                        )}
                    </div>
                    {run.error !== null && (
                        <p className="type-body break-words text-muted-foreground">
                            {run.error}
                        </p>
                    )}
                    {(working || stopped) && (
                        <ul className="flex flex-col gap-1.5">
                            {run.services.map((service) => (
                                <li
                                    key={service.id}
                                    className="flex items-center justify-between gap-4"
                                >
                                    <span className="min-w-0 truncate type-body">
                                        {service.name}
                                        {service.environmentName !== null && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                in {service.environmentName}
                                            </span>
                                        )}
                                    </span>
                                    <Status
                                        state={RESTART[service.state].tone}
                                        label={RESTART[service.state].label}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    {stopped && (
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                disabled={busy}
                                onClick={() => onContinue(false)}
                            >
                                {busy && <Spinner />}
                                Try again
                            </Button>
                            {run.canPutBack && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => onContinue(true)}
                                >
                                    <RotateCcw aria-hidden="true" />
                                    Put the old password back
                                </Button>
                            )}
                        </div>
                    )}
                </div>
            )}

            {!working && !stopped && (
                <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                    <p className="min-w-0 flex-1 basis-60 type-body text-muted-foreground">
                        {data.unavailable ??
                            'launchroom generates a new one and restarts the services that use it.'}
                    </p>
                    <Button
                        variant="outline"
                        disabled={data.unavailable !== null}
                        onClick={onChange}
                    >
                        <KeyRound aria-hidden="true" />
                        Change password
                    </Button>
                </div>
            )}
        </SettingsCard>
    );
}
