import { router } from '@inertiajs/react';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { TopBarActions } from '@/components/patterns/top-bar';
import { Button } from '@/components/ui/button';
import { cancel } from '@/routes/imports';

/**
 * Cancel import in the top bar: queued items stop, what was created stays,
 * and nothing at the source was ever touched.
 */
export function CancelImport({
    runId,
    started = false,
}: {
    runId: string;
    /** Once started, projects may already exist and stay. */
    started?: boolean;
}) {
    return (
        <TopBarActions>
            <ConfirmPopover
                title="Cancel this import?"
                consequence={
                    started
                        ? 'Items that haven’t started stop. Projects created so far stay, and nothing changes at the source.'
                        : 'The plan is dropped. Nothing was created, and nothing changes at the source.'
                }
                confirmLabel="Cancel import"
                tone="destructive"
                onConfirm={() => router.post(cancel(runId).url)}
            >
                <Button variant="ghost" size="sm">
                    Cancel import
                </Button>
            </ConfirmPopover>
        </TopBarActions>
    );
}
