import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { SidePanel, SheetSection } from '@/components/patterns/sheet';
import { Section } from '@/components/patterns/section';
import { StatusIcon, StatusPill, healthCheckState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { shortAge } from '@/lib/format';

type Health = App.Data.Servers.ServerHealthData;
type Check = App.Data.Servers.HealthCheckData;

/**
 * One line for the whole checklist (U36). It never says more than the
 * rows do: "All 12 checks pass" only when every check passed, a count of
 * the problems otherwise, and no green at all for an old report.
 */
export function healthHeadline(
    health: Health,
    serverDown = false,
): {
    state: 'active' | 'warning' | 'failed' | 'idle';
    label: string;
} {
    const failing = health.checks.filter((c) => c.state === 'critical').length;
    const warnings = health.checks.filter((c) => c.state === 'warning').length;
    const passing = health.checks.filter((c) => c.state === 'ok').length;

    if (health.collectedAt === null) {
        return { state: 'idle', label: 'Not reported yet' };
    }

    if (serverDown || health.stale) {
        return {
            state: 'idle',
            label: `Last host check ${shortAge(health.collectedAt)}`,
        };
    }

    if (failing > 0) {
        return {
            state: 'failed',
            label:
                `${failing} ${failing === 1 ? 'problem' : 'problems'}` +
                (warnings > 0
                    ? `, ${warnings} ${warnings === 1 ? 'needs' : 'need'} a look`
                    : ''),
        };
    }

    if (warnings > 0) {
        return {
            state: 'warning',
            label: `${warnings} ${warnings === 1 ? 'check needs' : 'checks need'} a look`,
        };
    }

    return passing === health.checks.length
        ? { state: 'active', label: `All ${passing} checks pass` }
        : {
              state: 'idle',
              label: `${passing} of ${health.checks.length} checks pass`,
          };
}

function CheckRow({ check, detailed }: { check: Check; detailed: boolean }) {
    const { state } = healthCheckState[check.state];
    const showDetail = detailed || check.state !== 'ok';

    return (
        <li className="flex items-start gap-3 py-2.5">
            <StatusIcon state={state} className="mt-0.5" />
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                    <span className="type-body">{check.label}</span>
                    <span className="min-w-0 type-small [overflow-wrap:anywhere] text-muted-foreground tabular-nums">
                        {check.value ?? 'Not reported'}
                    </span>
                </div>
                {showDetail && check.detail && (
                    <span className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {check.detail}
                    </span>
                )}
                {check.href && check.action && (
                    <Link
                        href={check.href}
                        className="w-fit rounded-sm type-small text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                    >
                        {check.action}
                    </Link>
                )}
            </div>
        </li>
    );
}

/**
 * Health (U36): one line for the checklist plus the checks that need
 * something, so a healthy server is one row. "All 12 checks" opens every
 * check with its explanation. On an offline server the last report is
 * history: no rows, no green, only when it was.
 */
export function ServerHealth({
    health,
    serverDown = false,
}: {
    health: Health;
    serverDown?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const { state, label } = healthHeadline(health, serverDown);
    const rank = { critical: 0, warning: 1, ok: 2, unknown: 3 } as const;
    const sorted = [...health.checks].sort(
        (a, b) => rank[a.state] - rank[b.state],
    );
    const problems = serverDown
        ? []
        : sorted.filter(
              (check) =>
                  check.state === 'critical' || check.state === 'warning',
          );

    return (
        <Section id="health" title="Health">
            <div className="flex flex-col rounded-xl border bg-card px-5 shadow-card">
                <div className="flex items-center gap-3 py-3.5">
                    <StatusIcon state={state} />
                    <span className="min-w-0 flex-1 type-body font-medium">
                        {label}
                    </span>
                    {health.checks.length > 0 && (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setOpen(true)}
                        >
                            {`All ${health.checks.length} checks`}
                        </Button>
                    )}
                </div>
                {problems.length > 0 && (
                    <ul className="divide-y border-t">
                        {problems.map((check) => (
                            <CheckRow
                                key={check.key}
                                check={check}
                                detailed={false}
                            />
                        ))}
                    </ul>
                )}
                {!serverDown && health.collectedAt && !health.stale && (
                    <p className="border-t py-3 type-small text-muted-foreground">
                        Host check {shortAge(health.collectedAt)}
                    </p>
                )}
            </div>

            <SidePanel
                open={open}
                onOpenChange={setOpen}
                title="Health"
                description={
                    health.collectedAt
                        ? `From the server’s last host check, ${shortAge(health.collectedAt)}.`
                        : 'The server hasn’t reported yet.'
                }
                status={<StatusPill state={state} label={label} />}
            >
                <SheetSection title="Checks">
                    <ul
                        className={
                            serverDown || health.stale
                                ? 'divide-y opacity-70'
                                : 'divide-y'
                        }
                    >
                        {sorted.map((check) => (
                            <CheckRow key={check.key} check={check} detailed />
                        ))}
                    </ul>
                </SheetSection>
            </SidePanel>
        </Section>
    );
}
