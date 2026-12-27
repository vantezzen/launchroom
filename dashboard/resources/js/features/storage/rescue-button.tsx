import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { ServerMoveDialog } from './server-move-dialog';

/** The way out when a server is down and its data can run elsewhere as it is. */
export function RescueButton({
    rescue,
    primary = false,
}: {
    rescue: App.Data.Storage.DataRescueData;
    primary?: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button
                size="sm"
                variant={primary ? 'default' : 'outline'}
                onClick={() => setOpen(true)}
            >
                {rescue.kind === 'service'
                    ? 'Start it on another server'
                    : 'Move the disk to another server'}
            </Button>
            <ServerMoveDialog
                moving={{
                    kind: rescue.kind,
                    id: rescue.id,
                    name: rescue.name,
                }}
                open={open}
                onOpenChange={setOpen}
            />
        </>
    );
}
