import { Logo } from '@/components/logo';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { ConnectGitHubForm } from '@/features/git/create-github-app-form';

/** Connects GitHub from New project; GitHub leads back to the same page. */
export function ConnectGitHubDialog({
    open,
    onOpenChange,
    onStart,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Before the page is left. */
    onStart: () => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <div className="flex items-center gap-3.5">
                    <Logo kind="github" size={44} decorative />
                    <div className="flex min-w-0 flex-col gap-1">
                        <DialogTitle>Connect GitHub</DialogTitle>
                        <DialogDescription>
                            Opens github.com and comes back to this page
                        </DialogDescription>
                    </div>
                </div>
                <ConnectGitHubForm
                    returnTo="new-project"
                    onStart={onStart}
                    cancel={
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                    }
                />
            </DialogContent>
        </Dialog>
    );
}
