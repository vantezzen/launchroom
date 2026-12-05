import type { ReactNode } from 'react';
import { AlreadySetUp, UnusableInvitation } from '@/features/auth/auth-notices';

export const title = 'Setup and invitations';

/**
 * The signed-out notices of U28 at a fixed height (the real pages fill the
 * viewport): setup opened after setup, and an invitation that expired or was
 * used, with and without a known inviter.
 */
function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <figure className="flex min-w-0 flex-col gap-2">
            <figcaption className="type-small text-muted-foreground">
                {label}
            </figcaption>
            <div className="overflow-hidden rounded-xl border [&>div]:!min-h-[520px]">
                {children}
            </div>
        </figure>
    );
}

export default function W2AuthStates() {
    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <Frame label="Setup, already done">
                <AlreadySetUp />
            </Frame>
            <Frame label="Invitation expired or used">
                <UnusableInvitation invitedBy="Mara Lindqvist" />
            </Frame>
            <Frame label="Invitation revoked (inviter unknown)">
                <UnusableInvitation invitedBy={null} />
            </Frame>
        </div>
    );
}
