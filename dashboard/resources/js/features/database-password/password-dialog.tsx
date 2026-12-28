import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import type { DatabasePassword } from './password-view';

/** What apps notice between the new password and their restart. */
function meanwhile(data: DatabasePassword): string {
    switch (data.mode) {
        case 'single':
            return `${data.engineLabel} knows one password at a time. Until a service has restarted, it keeps its open connections but can’t open new ones.`;
        case 'at_start':
            return `${data.engineLabel} reads its password when it starts, so it restarts first. Until a service has restarted too, it can’t connect.`;
        default:
            return `${data.engineLabel} accepts both passwords until every service has restarted.`;
    }
}

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-1.5">
            <h3 className="type-label text-muted-foreground">{title}</h3>
            {children}
        </section>
    );
}

/**
 * The confirmation before a database's password changes (D180): what
 * restarts, and what someone has to change by hand.
 */
export function PasswordDialog({
    open,
    onOpenChange,
    data,
    busy,
    error,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    data: DatabasePassword;
    busy: boolean;
    error: string | null;
    onConfirm: () => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[85dvh] overflow-y-auto">
                <DialogTitle>
                    Change the password of {data.serviceName}
                </DialogTitle>
                <DialogDescription>{meanwhile(data)}</DialogDescription>

                <div className="flex flex-col gap-5">
                    <Block title="Restarts">
                        <ul className="flex flex-col gap-1">
                            {data.restarts.map((service) => (
                                <li key={service.id} className="type-body">
                                    {service.name}
                                    {service.environmentName !== null && (
                                        <span className="text-muted-foreground">
                                            {' '}
                                            in {service.environmentName}
                                        </span>
                                    )}
                                </li>
                            ))}
                            <li className="type-body">
                                {data.serviceName}
                                <span className="text-muted-foreground">
                                    {' '}
                                    (offline for a few seconds)
                                </span>
                            </li>
                        </ul>
                        {data.openAccesses > 0 && (
                            <p className="type-small text-muted-foreground">
                                Open Temporary access to {data.serviceName} is
                                cut off by the restart.
                            </p>
                        )}
                    </Block>

                    <Block title="Change by hand">
                        {data.pasted.length > 0 && (
                            <ul className="flex flex-col gap-1">
                                {data.pasted.map((variable) => (
                                    <li
                                        key={variable.id}
                                        className="type-body break-words"
                                    >
                                        <span className="type-mono">
                                            {variable.key}
                                        </span>{' '}
                                        <span className="text-muted-foreground">
                                            {variable.serviceName === null
                                                ? `shared variable in ${variable.projectName}`
                                                : `of ${variable.serviceName} in ${variable.projectName}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="type-small text-muted-foreground">
                            {data.pasted.length > 0
                                ? 'These variables contain the password as text. Programs outside launchroom that connect to the database need the new one too.'
                                : 'Programs outside launchroom that connect to the database need the new password too.'}
                            {data.keepsRoot &&
                                ' The root password stays as it is.'}
                        </p>
                    </Block>

                    <InputError message={error ?? undefined} />
                </div>

                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="ghost">Cancel</Button>
                    </DialogClose>
                    <Button disabled={busy} onClick={onConfirm}>
                        {busy && <Spinner />}
                        Change password
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
