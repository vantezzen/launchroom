import { router } from '@inertiajs/react';
import { Radar, ServerOff } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { CopyValue } from '@/components/copy-value';
import { LearnMore } from '@/components/patterns/learn-more';
import { SettingsRow } from '@/components/settings/settings-card';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { update } from '@/routes/notifications/channels';

type Outage = App.Data.Alerts.OutageCoverageData;
type Channel = App.Data.Alerts.AlertChannelData;

function IconTile({
    icon: Icon,
    round = false,
}: {
    icon: LucideIcon;
    round?: boolean;
}) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex size-8 items-center justify-center border bg-card text-muted-foreground',
                round ? 'rounded-full' : 'rounded-md',
            )}
        >
            <Icon className="size-4" />
        </span>
    );
}

/**
 * The address for an outside monitor (D181): with one server, nothing
 * inside launchroom can report that the server is gone. Shown only while no
 * second server watches it.
 */
export function OutsideMonitor({
    outage,
    grouped = false,
}: {
    outage: Outage;
    /** Among Get started's steps: lines up with their round markers. */
    grouped?: boolean;
}) {
    return (
        <div className={cn('flex px-5 py-4', grouped ? 'gap-4' : 'gap-3')}>
            <span className="shrink-0">
                <IconTile icon={Radar} round={grouped} />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-3">
                <div className="flex flex-col gap-0.5">
                    <p className="type-body font-medium">Outside monitor</p>
                    <p className="type-small text-muted-foreground">
                        {outage.serverName} can’t report its own outage. A free
                        uptime monitor can, if it checks this address.{' '}
                        {!outage.publicAddress &&
                            'This dashboard isn’t on the public internet, so the monitor has to run on another machine in the same network. '}
                        <LearnMore page="observability/alerts#when-the-whole-server-is-down" />
                    </p>
                </div>
                <CopyValue
                    value={outage.monitorUrl}
                    label="monitor address"
                    className="w-full items-center"
                />
            </div>
        </div>
    );
}

/**
 * "Also when the dashboard is down" (OD7) for one channel: the servers send
 * the message themselves. Left out for email without an SMTP server.
 */
export function DashboardDownRow({
    outage,
    channel,
}: {
    outage: Outage;
    channel: Channel;
}) {
    if (channel.kind === 'email' && !outage.fallbackEmailAvailable) {
        return null;
    }

    return (
        <SettingsRow
            label="Also when the dashboard is down"
            htmlFor="dashboard-down"
            inline
            media={<IconTile icon={ServerOff} />}
            description={
                outage.outsideServerName === null
                    ? `${outage.serverName} then sends the message itself.`
                    : `${outage.serverName} then sends the message itself. If it is off too, ${outage.outsideServerName} does.`
            }
        >
            <Switch
                id="dashboard-down"
                checked={channel.fallback}
                onCheckedChange={(fallback) =>
                    router.patch(
                        update(channel.id).url,
                        { fallback, allowPrivateHosts: false },
                        { preserveScroll: true },
                    )
                }
            />
        </SettingsRow>
    );
}
