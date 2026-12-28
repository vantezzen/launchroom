import { Link } from '@inertiajs/react';
import { Lock, LockOpen } from 'lucide-react';

/**
 * The environment's protection (D128), read-only where its domains are;
 * one quiet line while it is off, so it can be found from here:
 * who can open them and which paths skip the sign-in, with where to
 * change it (project settings, Environments).
 */
export function ProtectionLine({
    protection,
    href,
}: {
    protection: App.Data.Domains.EnvironmentProtectionData;
    href: string | null;
}) {
    if (!protection.enabled) {
        return href === null ? null : (
            <p
                data-setting="domain-protection"
                className="flex flex-wrap items-center gap-x-2 gap-y-1 type-small text-muted-foreground"
            >
                <LockOpen aria-hidden="true" className="size-3.5 shrink-0" />
                Anyone with the address can open this environment.
                <Link
                    href={href}
                    className="rounded-sm text-signal underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                >
                    Limit to your team
                </Link>
            </p>
        );
    }

    const except = protection.exceptions;

    return (
        <div
            data-setting="domain-protection"
            className="flex flex-wrap items-start justify-between gap-3 rounded-xl border bg-card px-4 py-3"
        >
            <span className="flex min-w-0 items-start gap-3">
                <span
                    aria-hidden="true"
                    className="flex size-7 shrink-0 items-center justify-center rounded-md bg-recessed text-muted-foreground"
                >
                    <Lock className="size-3.5" />
                </span>
                <span className="flex min-w-0 flex-col gap-0.5">
                    <span className="type-body font-medium">
                        Only team members can open this environment
                    </span>
                    <span className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {except.length === 0
                            ? 'Visitors sign in with launchroom first.'
                            : `Visitors sign in with launchroom first, except under ${except.join(', ')}.`}
                    </span>
                </span>
            </span>
            {href && (
                <Link
                    href={href}
                    className="shrink-0 rounded-sm type-small text-signal underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                >
                    Change
                </Link>
            )}
        </div>
    );
}
