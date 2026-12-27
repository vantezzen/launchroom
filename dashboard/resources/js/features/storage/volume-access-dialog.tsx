import type { ReactNode } from 'react';
import { Callout } from '@/components/patterns/callout';
import { StorageImage } from '@/components/storage/storage-image';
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
import { keep, share } from '@/routes/services/volumes';
import { useStorageAction } from './request';

type Volume = Pick<
    App.Data.Canvas.VolumeData,
    'id' | 'mountPath' | 'severalServers' | 'accessRefusal' | 'storageName'
>;

/** "Use on several servers" of a volume on network storage, and the way back (D170). */
export function VolumeAccessDialog({
    instanceId,
    service,
    volume,
    unprotected,
    onClose,
}: {
    instanceId: string;
    service: string;
    volume: Volume;
    /** Nothing brings its files back when they get damaged. */
    unprotected: boolean;
    onClose: () => void;
}) {
    const { busy, run } = useStorageAction();
    const args = { serviceInstance: instanceId, volume: volume.id };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="gap-6 sm:max-w-lg">
                <VolumeAccessBody
                    service={service}
                    volume={volume}
                    unprotected={unprotected}
                    title={DialogTitle}
                    description={DialogDescription}
                />
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="ghost">
                            {volume.accessRefusal ? 'Close' : 'Cancel'}
                        </Button>
                    </DialogClose>
                    {!volume.accessRefusal && (
                        <Button
                            disabled={busy}
                            onClick={() =>
                                run(
                                    volume.severalServers
                                        ? keep(args)
                                        : share(args),
                                    {},
                                    onClose,
                                )
                            }
                        >
                            {busy && <Spinner />}
                            {volume.severalServers
                                ? 'Use on one server'
                                : 'Use on several servers'}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** What it means, without the buttons (the design gallery shows it on its own). */
export function VolumeAccessBody({
    service,
    volume,
    unprotected,
    title: Title,
    description: Description,
}: {
    service: string;
    volume: Volume;
    unprotected: boolean;
    title: React.ElementType<{ children: ReactNode; className?: string }>;
    description: React.ElementType<{ children: ReactNode; className?: string }>;
}) {
    if (volume.accessRefusal) {
        return (
            <div className="flex flex-col gap-1.5">
                <Title className="type-heading">
                    {volume.severalServers
                        ? `${volume.mountPath} can’t go back to one server yet`
                        : `${volume.mountPath} can’t be used on several servers yet`}
                </Title>
                <Description className="type-body text-muted-foreground">
                    {volume.accessRefusal}
                </Description>
            </div>
        );
    }

    if (volume.severalServers) {
        return (
            <div className="flex flex-col gap-1.5">
                <Title className="type-heading">
                    Use {volume.mountPath} on one server
                </Title>
                <Description className="type-body text-muted-foreground">
                    {service} stays on the server it runs on now and can’t run
                    on others. Its files stay on {volume.storageName}.
                </Description>
            </div>
        );
    }

    return (
        <>
            <div className="flex flex-col gap-1.5">
                <Title className="type-heading">
                    Use {volume.mountPath} on several servers
                </Title>
                <Description className="type-body text-muted-foreground">
                    Replicas of {service} on different servers read and write
                    the same files at the same time.
                </Description>
            </div>
            <div className="flex justify-center rounded-xl border bg-recessed py-1">
                <StorageImage type="network" status="online" size={168} />
            </div>
            <ul className="flex flex-col gap-3 type-body">
                <li>
                    <span className="font-medium">Usually works</span>
                    <span className="block text-muted-foreground">
                        Uploads and generated files. A Bucket is the safer
                        choice for uploads.
                    </span>
                </li>
                <li>
                    <span className="font-medium">Gets damaged</span>
                    <span className="block text-muted-foreground">
                        SQLite files, and anything that expects to be the only
                        one writing. Databases don’t work with this, also not
                        from an image of your own.
                    </span>
                </li>
            </ul>
            {unprotected && (
                <Callout tone="warning" title="This volume isn’t backed up">
                    A backup is the only way back if two replicas damage a file.
                </Callout>
            )}
        </>
    );
}
