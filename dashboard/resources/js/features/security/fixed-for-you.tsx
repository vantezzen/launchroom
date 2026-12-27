import { Link } from '@inertiajs/react';
import { FileLock2, PackageCheck } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { MetaLine } from '@/components/patterns/meta-line';
import { Section } from '@/components/patterns/section';
import { StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import { card, versionText } from './format';
import { fixedForYouSummary, lockfileNotes } from './shape';

type Fixes = App.Data.Security.AutomaticFixesData;
type Fix = App.Data.Security.AutomaticFixData;

/** Rows before "Show N more". */
const ROWS = 5;

/**
 * "Fixed automatically" (docs/22 §9.2, D140): what security updates fixed at
 * build time in the last 30 days and what is on its way, one row per
 * package and service with the versions and the deployment that carried
 * it. Calm on purpose: nothing here needs anyone, so it is a quiet card
 * with the count as its headline. A lockfile that still asks for the old
 * version gets one line at the bottom, for the next time someone works on
 * the project. A failed update says so in its row; the notification and
 * "Action needed" (when urgent) carry the rest.
 */
export function FixedForYou({ fixes }: { fixes: Fixes }) {
    const [all, setAll] = useState(false);
    const shown = all ? fixes.fixes : fixes.fixes.slice(0, ROWS);
    const more = fixes.fixes.length - shown.length;
    const live = fixes.fixes.some((f) => f.status === 'deployed');
    const notes = lockfileNotes(fixes.fixes);
    const { headline, meta } = fixedForYouSummary(fixes);

    return (
        <Section
            id="fixed-for-you"
            className="scroll-mt-20"
            title={live ? 'Fixed automatically' : 'Fixing automatically'}
        >
            <div className={cn(card, 'overflow-hidden')}>
                <div className="flex items-center gap-4 px-5 py-4 sm:px-6">
                    <span
                        aria-hidden="true"
                        className="flex size-10 shrink-0 items-center justify-center rounded-[12px] bg-status-ok-soft text-status-ok"
                    >
                        <PackageCheck className="size-5" />
                    </span>
                    <div className="flex min-w-0 flex-col gap-0.5">
                        <p className="type-heading">{headline}</p>
                        {meta.length > 0 && (
                            <MetaLine className="type-small text-muted-foreground">
                                {meta.map((item) =>
                                    item.warning ? (
                                        <span
                                            key={item.text}
                                            className="inline-flex items-center gap-1.5 text-foreground"
                                        >
                                            <StatusIcon state="warning" />
                                            {item.text}
                                        </span>
                                    ) : (
                                        <span key={item.text}>{item.text}</span>
                                    ),
                                )}
                            </MetaLine>
                        )}
                    </div>
                </div>

                <ul aria-label="Security updates" className="divide-y border-t">
                    {shown.map((fix) => (
                        <FixRow key={fix.id} fix={fix} />
                    ))}
                </ul>

                {more > 0 && (
                    <div className="border-t px-3 py-2 sm:px-4">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setAll(true)}
                        >
                            Show {plural(more, 'more update')}
                        </Button>
                    </div>
                )}

                {notes.length > 0 && (
                    <ul
                        aria-label="Lockfiles to update"
                        className="flex flex-col gap-2 border-t bg-recessed px-5 py-3.5 sm:px-6"
                    >
                        {notes.map((note) => (
                            <li
                                key={note.key}
                                className="flex items-start gap-2.5 type-small text-muted-foreground"
                            >
                                <FileLock2
                                    aria-hidden="true"
                                    className="mt-0.5 size-3.5 shrink-0"
                                />
                                <span className="min-w-0">
                                    <code className="type-mono-small text-foreground">
                                        {note.lockfile}
                                    </code>{' '}
                                    {note.text}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Section>
    );
}

const STATUS: Record<string, { state: App.Enums.StatusTone; word: string }> = {
    deployed: { state: 'active', word: 'Live' },
    pending: { state: 'progress', word: 'Updating' },
    failed: { state: 'warning', word: 'Didn’t go live' },
};

function FixRow({ fix }: { fix: Fix }) {
    const status = STATUS[fix.status] ?? STATUS.pending;
    const where =
        fix.service.environmentName.toLowerCase() === 'production'
            ? `${fix.service.name} in ${fix.service.projectName}`
            : `${fix.service.name} in ${fix.service.projectName} (${fix.service.environmentName})`;
    const state = (
        <span className="flex flex-col items-end gap-0.5 text-right">
            <span className="inline-flex items-center gap-1.5 type-small font-medium">
                <StatusIcon state={status.state} />
                {status.word}
            </span>
            <span className="type-small text-muted-foreground tabular-nums">
                <TimeAgo value={fix.at} />
            </span>
        </span>
    );

    return (
        <li
            data-fix-status={fix.status}
            className="grid grid-cols-[20px_minmax(0,1fr)_auto] items-start gap-x-3 px-5 py-3 sm:px-6"
        >
            <Logo
                kind={fix.service.logo ?? 'app'}
                name={fix.service.name}
                size={20}
                decorative
                className="mt-0.5"
            />
            <div className="flex min-w-0 flex-col gap-0.5">
                <p className="flex min-w-0 flex-wrap items-baseline gap-x-2">
                    <code className="truncate type-mono font-medium">
                        {fix.package}
                    </code>
                    <code className="type-mono-small text-muted-foreground">
                        {versionText(fix.fromVersion)}
                        <span aria-label="to"> → </span>
                        <span className="text-foreground">
                            {versionText(fix.toVersion)}
                        </span>
                    </code>
                </p>
                <p className="truncate type-small text-muted-foreground">
                    {where}
                    {fix.vulnerabilities > 0
                        ? `, ${plural(fix.vulnerabilities, 'vulnerability', 'vulnerabilities')}`
                        : ''}
                </p>
                {fix.failure && (
                    <p className="type-small text-foreground">{fix.failure}</p>
                )}
            </div>
            {fix.deploymentHref ? (
                <Link
                    href={fix.deploymentHref}
                    className="-m-1 rounded-md p-1 hover:bg-hover focus-visible:outline-2 focus-visible:outline-signal"
                    aria-label={`${status.word}: open the deployment of ${fix.service.name}`}
                >
                    {state}
                </Link>
            ) : (
                state
            )}
        </li>
    );
}
