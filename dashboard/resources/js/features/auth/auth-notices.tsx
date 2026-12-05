import { Link } from '@inertiajs/react';
import { MailX } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { login } from '@/routes';
import { AuthFrame } from './auth-frame';

/**
 * `/setup` after setup (U28): the installer's link opened again. Calm, with
 * the way forward, never a 404.
 */
export function AlreadySetUp() {
    return (
        <AuthFrame
            title="launchroom is set up"
            description="The owner account exists. Sign in to continue."
        >
            <Button asChild size="lg" className="w-full">
                <Link href={login()}>Sign in</Link>
            </Button>
            <p className="text-center type-small text-muted-foreground">
                Need an account? Ask someone on your team for an invitation.
            </p>
        </AuthFrame>
    );
}

/**
 * An invitation that can't be used any more (U28): expired, already used or
 * revoked. Says what happened and who to ask, with sign-in for people who
 * already joined.
 */
export function UnusableInvitation({
    invitedBy,
}: {
    invitedBy: string | null;
}) {
    return (
        <AuthFrame
            title="This invitation can’t be used"
            description={`It has expired or was already used. Ask ${invitedBy ?? 'the person who invited you'} for a new one.`}
            media={
                <span className="flex size-12 items-center justify-center rounded-xl border bg-card">
                    <MailX
                        className="size-6 text-muted-foreground"
                        aria-hidden="true"
                    />
                </span>
            }
        >
            <Button asChild variant="outline" size="lg" className="w-full">
                <Link href={login()}>Sign in</Link>
            </Button>
            <p className="text-center type-small text-muted-foreground">
                Already joined? Sign in to open the team.
            </p>
        </AuthFrame>
    );
}
