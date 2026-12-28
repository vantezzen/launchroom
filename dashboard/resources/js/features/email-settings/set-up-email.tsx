import { Link } from '@inertiajs/react';
import { edit as editEmail } from '@/routes/email-settings';

/**
 * The way to Settings → Email wherever something needs mail: a link for
 * instance owners, else who to ask.
 */
export function SetUpEmail({ canSetUp }: { canSetUp: boolean }) {
    return canSetUp ? (
        <Link
            href={editEmail().url}
            className="rounded-sm text-signal underline decoration-signal/40 underline-offset-4 hover:decoration-signal focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
        >
            Set up email
        </Link>
    ) : (
        <>An owner of this launchroom can set it up in Settings → Email.</>
    );
}
