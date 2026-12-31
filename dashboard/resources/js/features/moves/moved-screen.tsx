import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import { CopyButton } from '@/components/copy-button';
import { Button } from '@/components/ui/button';
import { AuthFrame } from '@/features/auth/auth-frame';

export type MovedProps = {
    /** The new dashboard's address. */
    movedTo: string;
    /** Settings → Move launchroom here: the DNS records, for instance owners. */
    summaryHref?: string | null;
    /** The new address still leads here: opening it would only show this page again. */
    waitsForDns?: boolean;
};

/**
 * Every page of the old dashboard after the hand-over (docs/14 §13.4):
 * where launchroom went, and, for instance owners, the way to the DNS
 * records to change (Settings → Move launchroom stays readable here).
 */
export function MovedScreen({
    movedTo,
    summaryHref,
    waitsForDns = false,
}: MovedProps) {
    if (waitsForDns) {
        return (
            <AuthFrame
                title="launchroom moved"
                description="It runs on a new server now. This address still points to the old one."
                footer="Once the DNS record points to the new server, this address opens the new dashboard."
            >
                {summaryHref && (
                    <div className="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-card">
                        <Button asChild className="w-full">
                            <Link href={summaryHref}>Show the DNS records</Link>
                        </Button>
                        <p className="text-center type-small text-muted-foreground">
                            For instance owners. Sign in as usual.
                        </p>
                    </div>
                )}
            </AuthFrame>
        );
    }

    return (
        <AuthFrame
            title="launchroom moved"
            description="This dashboard handed over to a new server. Changes happen there now."
            footer="If the address doesn’t open yet, its DNS record still points at this machine."
        >
            <div className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-card">
                <span className="flex min-w-0 items-center justify-center gap-1">
                    <code className="type-mono break-all">{movedTo}</code>
                    <CopyButton
                        value={movedTo}
                        label="new dashboard address"
                        size="xs"
                    />
                </span>
                <Button asChild className="w-full">
                    <a href={movedTo}>
                        Open the new dashboard
                        <ArrowUpRight aria-hidden="true" />
                    </a>
                </Button>
            </div>
            {summaryHref && (
                <p className="text-center type-small text-muted-foreground">
                    Instance owners see which DNS records to change, with a live
                    check for each.{' '}
                    <Link
                        href={summaryHref}
                        className="font-medium text-foreground underline underline-offset-4"
                    >
                        Show the DNS records
                    </Link>
                </p>
            )}
        </AuthFrame>
    );
}
