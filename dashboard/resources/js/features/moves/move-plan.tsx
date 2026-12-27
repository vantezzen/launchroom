import { Ban, Cpu, Globe, Hammer, Info, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Section } from '@/components/patterns/section';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { formatBytes, formatEstimate } from '@/lib/format';

type PlanItem = App.Data.Moves.MovePlanItemData;

function Note({
    icon,
    children,
    tone = 'neutral',
}: {
    icon: ReactNode;
    children: ReactNode;
    tone?: 'neutral' | 'warning' | 'blocker';
}) {
    return (
        <div
            className={
                tone === 'blocker'
                    ? 'flex items-start gap-3 rounded-xl border border-status-error/40 bg-status-error-soft px-4 py-3'
                    : tone === 'warning'
                      ? 'flex items-start gap-3 rounded-xl border bg-status-progress-soft px-4 py-3'
                      : 'flex items-start gap-3 rounded-xl border bg-card px-4 py-3'
            }
        >
            <span className="mt-0.5 shrink-0">{icon}</span>
            <p className="min-w-0 type-small">{children}</p>
        </div>
    );
}

/**
 * What a move does (docs/14 §13.2): what stops it, what to know, the
 * services without downtime and the ones that stop while their data is
 * copied, each for how long. `onLeaveOut` lets one stay for now.
 */
export function MovePlanView({
    plan,
    onLeaveOut,
    onCheckAgain,
}: {
    plan: App.Data.Moves.MovePlanData;
    onLeaveOut?: (item: PlanItem, out: boolean) => void;
    /** Loads the plan again, after a registry didn’t answer. */
    onCheckAgain?: () => void;
}) {
    const stateless = plan.items.filter((item) => item.kind === 'stateless');
    const stateful = plan.items.filter((item) => item.kind !== 'stateless');
    const target = plan.target?.name ?? 'the new server';

    return (
        <div className="flex flex-col gap-8">
            {(plan.blockers.length > 0 ||
                plan.warnings.length > 0 ||
                plan.platformTo !== null ||
                plan.addsEdge) && (
                <div className="flex flex-col gap-2">
                    {plan.blockers.map((blocker) => (
                        <Note
                            key={blocker}
                            tone="blocker"
                            icon={
                                <Ban
                                    aria-hidden="true"
                                    className="size-4 text-status-error"
                                />
                            }
                        >
                            <span className="sr-only">Blocks the move: </span>
                            {blocker}
                        </Note>
                    ))}
                    {plan.checkAgain && onCheckAgain && (
                        <Button
                            variant="outline"
                            size="sm"
                            className="self-start"
                            onClick={onCheckAgain}
                        >
                            Try again
                        </Button>
                    )}
                    {plan.platformTo !== null && (
                        <Note
                            icon={
                                <Cpu
                                    aria-hidden="true"
                                    className="size-4 text-muted-foreground"
                                />
                            }
                        >
                            {plan.source.name} runs {plan.platformFrom},{' '}
                            {target} runs {plan.platformTo}. Apps built from
                            source are built again for {plan.platformTo} before
                            they switch over. Databases and registry images are
                            pulled for {plan.platformTo}, so an image that only
                            exists for {plan.platformFrom} can’t move.
                        </Note>
                    )}
                    {plan.addsEdge && (
                        <Note
                            icon={
                                <Globe
                                    aria-hidden="true"
                                    className="size-4 text-muted-foreground"
                                />
                            }
                        >
                            {target} starts serving traffic first, so your
                            domains keep working while you change DNS.
                        </Note>
                    )}
                    {plan.warnings.map((warning) => (
                        <Note
                            key={warning}
                            tone="warning"
                            icon={
                                <TriangleAlert
                                    aria-hidden="true"
                                    className="size-4 text-status-progress"
                                />
                            }
                        >
                            {warning}
                        </Note>
                    ))}
                </div>
            )}

            {stateless.length === 0 && stateful.length === 0 && (
                // Empty sections say nothing: one line instead (U37).
                <p className="type-body text-muted-foreground">
                    Nothing to move: no apps or data run on {plan.source.name}.
                </p>
            )}

            {stateless.length > 0 && (
                <Section
                    title="Moves without downtime"
                    description="Each one starts on the new server before the old copy stops."
                >
                    {
                        <ul className="flex flex-col divide-y rounded-xl border bg-card shadow-card">
                            {stateless.map((item) => (
                                <li
                                    key={item.instanceId}
                                    className="flex flex-wrap items-center justify-between gap-2 px-5 py-3"
                                >
                                    <span className="min-w-0 type-body break-words">
                                        {item.name}
                                    </span>
                                    {item.rebuild && (
                                        <RebuildBadge
                                            platform={plan.platformTo}
                                        />
                                    )}
                                </li>
                            ))}
                        </ul>
                    }
                </Section>
            )}

            {stateful.length > 0 && (
                <Section
                    title="Stops while it’s copied"
                    description={`One at a time. Each one is down for its whole copy, then starts on ${target}.`}
                >
                    {
                        <ul className="flex flex-col divide-y rounded-xl border bg-card shadow-card">
                            {stateful.map((item) => (
                                <li
                                    key={item.instanceId}
                                    className="flex flex-col gap-1 px-5 py-4"
                                >
                                    <div className="flex items-start justify-between gap-4">
                                        <div className="flex min-w-0 flex-col gap-1">
                                            <span className="type-body break-words">
                                                {item.name}
                                            </span>
                                            <span className="type-small tabular-nums">
                                                {item.downtimeSeconds === null
                                                    ? 'Downtime not known'
                                                    : `Down ${formatEstimate(item.downtimeSeconds)}`}
                                            </span>
                                        </div>
                                        {onLeaveOut &&
                                            item.volumes.length > 0 && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    aria-label={`Leave ${item.name} out`}
                                                    onClick={() =>
                                                        onLeaveOut(item, true)
                                                    }
                                                >
                                                    Leave out
                                                </Button>
                                            )}
                                    </div>
                                    <span className="flex flex-wrap items-center gap-x-3 gap-y-1 type-small text-muted-foreground">
                                        <span>{item.engine ?? 'Files'}</span>
                                        <span>
                                            {item.expectedBytes === null
                                                ? 'size unknown'
                                                : `${formatBytes(item.expectedBytes)} to copy`}
                                        </span>
                                        {item.rebuild && (
                                            <RebuildBadge
                                                platform={plan.platformTo}
                                            />
                                        )}
                                    </span>
                                    {item.stops.length > 0 && (
                                        <span className="type-small text-muted-foreground">
                                            Stops with it:{' '}
                                            {item.stops.join(', ')}
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    }
                </Section>
            )}

            {plan.leftOut.length > 0 && (
                <Section
                    title={`Stays on ${plan.source.name}`}
                    description={`These keep running there. Move them later, before you retire ${plan.source.name}.`}
                >
                    <ul className="flex flex-col divide-y rounded-xl border bg-card shadow-card">
                        {plan.leftOut.map((item) => (
                            <li
                                key={item.instanceId}
                                className="flex flex-wrap items-center justify-between gap-2 px-5 py-3"
                            >
                                <span className="flex min-w-0 flex-col gap-0.5">
                                    <span className="type-body break-words">
                                        {item.name}
                                    </span>
                                    <span className="type-small text-muted-foreground">
                                        {item.engine ?? 'Files'}
                                        {item.expectedBytes !== null &&
                                            `, ${formatBytes(item.expectedBytes)}`}
                                    </span>
                                </span>
                                {onLeaveOut && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        aria-label={`Move ${item.name} too`}
                                        onClick={() => onLeaveOut(item, false)}
                                    >
                                        Move too
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                </Section>
            )}

            {stateful.length > 0 && (
                <Note
                    icon={
                        <Info
                            aria-hidden="true"
                            className="size-4 text-muted-foreground"
                        />
                    }
                >
                    {plan.downtimeSeconds === null
                        ? 'Some sizes are unknown, so the total downtime can’t be estimated.'
                        : `Total downtime: ${formatEstimate(plan.downtimeSeconds)}, spread over ${stateful.length} ${stateful.length === 1 ? 'service' : 'services'}.`}
                    {plan.copyBytes !== null &&
                        ` ${formatBytes(plan.copyBytes)} to copy.`}{' '}
                    Estimates assume about 20 MB/s between the servers.
                </Note>
            )}
        </div>
    );
}

function RebuildBadge({ platform }: { platform: string | null }) {
    return (
        <span className="inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 type-small text-muted-foreground">
            <Hammer aria-hidden="true" className="size-3" />
            Rebuilt for {platform ?? 'the new server'}
        </span>
    );
}

/** Images that don’t say which processors they’re for: each named, accepted together. */
export function AcceptImages({
    images,
    accepted,
    onChange,
}: {
    images: string[];
    accepted: boolean;
    onChange: (accepted: boolean) => void;
}) {
    if (images.length === 0) {
        return null;
    }

    return (
        <div className="flex items-start gap-3">
            <Checkbox
                id="accept-images"
                className="mt-0.5"
                checked={accepted}
                onCheckedChange={(checked) => onChange(checked === true)}
            />
            <Label
                htmlFor="accept-images"
                className="flex flex-col gap-1 font-normal"
            >
                <span className="type-body font-medium">
                    {images.length === 1
                        ? 'Move it anyway'
                        : 'Move them anyway'}
                </span>
                {images.map((image) => (
                    <span
                        key={image}
                        className="type-small text-muted-foreground"
                    >
                        {image}
                    </span>
                ))}
            </Label>
        </div>
    );
}
