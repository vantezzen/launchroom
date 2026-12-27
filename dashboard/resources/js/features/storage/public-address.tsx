import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { confirmPublic } from '@/routes/storage';
import type { Storage } from './format';
import { useStorageAction } from './request';

/** What a public address means for the files, in the words of docs/09 §6.7. */
export function PublicAddressText({
    server,
    publicIp,
    firewallOff,
}: {
    server: string;
    publicIp: string | null;
    firewallOff: boolean;
}) {
    return (
        <div className="flex flex-col gap-3 type-body text-muted-foreground">
            <p>
                NFS as launchroom uses it has no password and no encryption:
                anyone between {server} and the storage can read and change the
                data.
            </p>
            <p>
                The storage only checks which address a request comes from, and
                every app on {server} uses the same one.{' '}
                {firewallOff
                    ? `The firewall on ${server} is off, so every app there can reach your files.`
                    : 'launchroom’s firewall keeps apps away from it.'}
            </p>
            <p>
                If you use it anyway, allow only{' '}
                {publicIp ? (
                    <span className="type-mono-small text-foreground">
                        {publicIp}
                    </span>
                ) : (
                    `the address of ${server}`
                )}{' '}
                on the storage.
            </p>
        </div>
    );
}

/** The question about a public address, from the storage's page. */
export function PublicAddressButton({
    storage,
    server,
    address = server.address,
}: {
    storage: Storage;
    server: {
        name: string;
        address?: string | null;
        publicIp: string | null;
        firewallOff: boolean;
    };
    address?: string | null;
}) {
    const [open, setOpen] = useState(false);
    const { busy, run } = useStorageAction();
    const where = address ?? storage.address?.host ?? storage.name;

    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                Check and confirm
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogTitle>{where} is a public address</DialogTitle>
                    <PublicAddressText
                        server={server.name}
                        publicIp={server.publicIp}
                        firewallOff={server.firewallOff}
                    />
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="ghost">Cancel</Button>
                        </DialogClose>
                        <Button
                            disabled={busy}
                            onClick={() =>
                                void run(confirmPublic(storage.id), {}, () =>
                                    setOpen(false),
                                )
                            }
                        >
                            {busy && <Spinner />}
                            Use this storage
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
