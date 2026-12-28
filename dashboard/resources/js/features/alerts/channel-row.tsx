import { router } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { MetaLine } from '@/components/patterns/meta-line';
import { Status, StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
} from '@/components/ui/popover';
import { vocabulary } from '@/lib/vocabulary';
import { destroy, test, update } from '@/routes/notifications/channels';
import { SetUpEmail } from '@/features/email-settings/set-up-email';
import { SettingsRow } from '@/components/settings/settings-card';

type Channel = App.Data.Alerts.AlertChannelData;
type NewsEvent = App.Enums.Alerts.AlertDeliveryEvent;

/** What "Send a test" answered, shown in the row (docs/15 §3.6). */
export type TestResult = { channel: string; ok: boolean; message: string };

/** News a channel can hear besides alerts (D124, D134), with its words. */
export const NEWS_EVENTS: { value: NewsEvent; label: string; short: string }[] =
    (
        [
            ['live', 'deploys going live'],
            ['rolled_back', 'rollbacks'],
            ['preview_ready', 'previews ready'],
            ['import_finished', 'finished imports'],
            ['import_needs_you', 'imports that need input'],
        ] as const
    ).map(([value, short]) => ({
        value,
        label: vocabulary.Alerts.AlertDeliveryEvent[value].label,
        short,
    }));

/** "Also deploys going live and previews ready", or null. */
export function newsLine(events: NewsEvent[]): string | null {
    const words = NEWS_EVENTS.filter((event) =>
        events.includes(event.value),
    ).map((event) => event.short);

    if (words.length === 0) {
        return null;
    }

    const list =
        words.length === 1
            ? words[0]
            : `${words.slice(0, -1).join(', ')} and ${words.at(-1)}`;

    return `Also notifies about ${list}`;
}

function Delivery({
    channel,
    noEmail,
}: {
    channel: Channel;
    noEmail: { canSetUp: boolean } | null;
}) {
    if (!channel.enabled) {
        return <Status state="idle" label="Paused" />;
    }

    if (noEmail) {
        return (
            <span className="flex flex-col gap-0.5">
                <Status state="warning" label="Email isn’t set up" />
                <span className="pl-5">
                    <SetUpEmail canSetUp={noEmail.canSetUp} />
                </span>
            </span>
        );
    }

    if (channel.lastDeliveryOk === false) {
        return (
            <span className="flex flex-col gap-0.5">
                <Status state="failed" label="The last message didn't arrive" />
                {channel.lastError && (
                    <span className="pl-5 break-words">
                        {channel.lastError}
                    </span>
                )}
            </span>
        );
    }

    if (channel.lastDeliveryAt) {
        return (
            <MetaLine>
                <span>
                    Delivered <TimeAgo value={channel.lastDeliveryAt} />
                </span>
                {channel.minSeverity === 'critical' && 'Critical alerts only'}
            </MetaLine>
        );
    }

    return (
        <MetaLine>
            Nothing sent yet
            {channel.minSeverity === 'critical' && 'Critical alerts only'}
        </MetaLine>
    );
}

/**
 * One channel (docs/15 §3.6): what it is and where it goes, how the last
 * message went, "Send test" as the visible action and the rest behind ⋯
 * (remove confirmed in a popover).
 */
export function ChannelRow({
    channel,
    highlight = false,
    fallback,
    testResult = null,
    noEmail = null,
}: {
    channel: Channel;
    /** Just added: the test button is the next step. */
    highlight?: boolean;
    /** The last "Send a test" answer for this channel, shown under it. */
    testResult?: TestResult | null;
    /** An email channel while this launchroom can't send email. */
    noEmail?: { canSetUp: boolean } | null;
    /** Instance owners: "Also use it when launchroom itself is down" (fallback channel). */
    fallback?: { canSet: boolean; emailAvailable: boolean };
}) {
    const canFallback =
        (fallback?.canSet ?? false) &&
        (channel.kind !== 'email' || (fallback?.emailAvailable ?? false));
    const [popover, setPopover] = useState<'remove' | 'news' | null>(null);
    const [testing, setTesting] = useState(false);
    const news = newsLine(channel.events);
    const target =
        channel.kind === 'email'
            ? channel.recipients.join(', ')
            : (channel.hint ?? '');
    const patch = (data: Partial<App.Data.Alerts.AlertChannelUpdateInput>) =>
        router.patch(update(channel.id).url, data, { preserveScroll: true });

    return (
        <SettingsRow
            label={channel.name}
            media={<Logo kind={channel.kind} size={32} name={channel.kind} />}
            description={
                <span className="flex flex-col gap-1">
                    {target !== '' && target !== channel.name && (
                        <span className="truncate type-mono-small">
                            {target}
                        </span>
                    )}
                    {testResult !== null && !testing ? (
                        <span
                            className="flex items-start gap-1.5 type-body text-foreground"
                            role="status"
                        >
                            <StatusIcon
                                state={testResult.ok ? 'active' : 'failed'}
                                className="mt-[3px]"
                            />
                            <span className="min-w-0 break-words">
                                {testResult.ok
                                    ? ''
                                    : 'The test didn’t arrive. '}
                                {testResult.message}
                            </span>
                        </span>
                    ) : (
                        <Delivery channel={channel} noEmail={noEmail} />
                    )}
                    {news !== null && (
                        <span className="type-small text-muted-foreground">
                            {news}
                        </span>
                    )}
                    {channel.fallback && (
                        <span className="type-small text-muted-foreground">
                            Also used by your servers when the dashboard is down
                            {channel.allowPrivateHosts &&
                                ', private address allowed'}
                        </span>
                    )}
                </span>
            }
            align="start"
        >
            {channel.canManage && (
                <>
                    <Button
                        size="sm"
                        variant={highlight ? 'default' : 'outline'}
                        disabled={testing}
                        onClick={() =>
                            router.post(
                                test(channel.id).url,
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setTesting(true),
                                    onFinish: () => setTesting(false),
                                },
                            )
                        }
                    >
                        {testing ? 'Sending…' : 'Send test'}
                    </Button>
                    <Popover
                        open={popover !== null}
                        onOpenChange={(open) => !open && setPopover(null)}
                    >
                        <DropdownMenu modal={false}>
                            <PopoverAnchor asChild>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        aria-label={`Options for ${channel.name}`}
                                    >
                                        <MoreHorizontal aria-hidden="true" />
                                    </Button>
                                </DropdownMenuTrigger>
                            </PopoverAnchor>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem
                                    onSelect={() => setPopover('news')}
                                >
                                    Deploy news…
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() =>
                                        patch({ enabled: !channel.enabled })
                                    }
                                >
                                    {channel.enabled ? 'Pause' : 'Resume'}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() =>
                                        patch({
                                            minSeverity:
                                                channel.minSeverity ===
                                                'critical'
                                                    ? 'warning'
                                                    : 'critical',
                                        })
                                    }
                                >
                                    {channel.minSeverity === 'critical'
                                        ? 'Send every alert'
                                        : 'Only critical alerts'}
                                </DropdownMenuItem>
                                {channel.kind === 'webhook' && (
                                    <DropdownMenuItem
                                        onSelect={() =>
                                            patch({ rotateSecret: true })
                                        }
                                    >
                                        New signing secret
                                    </DropdownMenuItem>
                                )}
                                {(canFallback || channel.fallback) &&
                                    fallback?.canSet && (
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                patch({
                                                    fallback: !channel.fallback,
                                                    allowPrivateHosts: false,
                                                })
                                            }
                                        >
                                            {channel.fallback
                                                ? 'Don’t use when the dashboard is down'
                                                : 'Also use when the dashboard is down'}
                                        </DropdownMenuItem>
                                    )}
                                {channel.fallback &&
                                    fallback?.canSet &&
                                    channel.kind !== 'email' && (
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                patch({
                                                    fallback: true,
                                                    allowPrivateHosts:
                                                        !channel.allowPrivateHosts,
                                                })
                                            }
                                        >
                                            {channel.allowPrivateHosts
                                                ? 'Refuse private addresses'
                                                : 'Allow a private address'}
                                        </DropdownMenuItem>
                                    )}
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    className="text-status-error focus:text-status-error"
                                    onSelect={() => setPopover('remove')}
                                >
                                    Remove…
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <PopoverContent
                            align="end"
                            className="flex w-80 flex-col gap-3"
                        >
                            {popover === 'news' ? (
                                <NewsChoice
                                    channel={channel}
                                    onSave={(events) => {
                                        patch({ events });
                                        setPopover(null);
                                    }}
                                    onCancel={() => setPopover(null)}
                                />
                            ) : (
                                <>
                                    <div className="flex flex-col gap-1">
                                        <p className="type-label">
                                            Remove {channel.name}?
                                        </p>
                                        <p className="type-body text-muted-foreground">
                                            Alerts stop going here. Other
                                            channels keep getting them.
                                        </p>
                                    </div>
                                    <div className="flex justify-end gap-2">
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => setPopover(null)}
                                        >
                                            Cancel
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="destructive"
                                            onClick={() =>
                                                router.delete(
                                                    destroy(channel.id).url,
                                                    {
                                                        preserveScroll: true,
                                                        onFinish: () =>
                                                            setPopover(null),
                                                    },
                                                )
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                </>
                            )}
                        </PopoverContent>
                    </Popover>
                </>
            )}
        </SettingsRow>
    );
}

/**
 * "Deploy news…": what the channel hears besides alerts, as checkboxes
 * (D124). Alerts themselves always go to every channel.
 */
function NewsChoice({
    channel,
    onSave,
    onCancel,
}: {
    channel: Channel;
    onSave: (events: NewsEvent[]) => void;
    onCancel: () => void;
}) {
    const [events, setEvents] = useState<NewsEvent[]>(channel.events);

    return (
        <>
            <div className="flex flex-col gap-1">
                <p className="type-label">Deploy news for {channel.name}</p>
                <p className="type-small text-muted-foreground">
                    Alerts are always sent here. Deploy news is optional.
                </p>
            </div>
            <div className="flex flex-col gap-2.5">
                {NEWS_EVENTS.map((event) => (
                    <label
                        key={event.value}
                        className="flex items-center gap-2.5 type-body"
                    >
                        <Checkbox
                            checked={events.includes(event.value)}
                            onCheckedChange={(on) =>
                                setEvents((current) =>
                                    on === true
                                        ? [...current, event.value]
                                        : current.filter(
                                              (value) => value !== event.value,
                                          ),
                                )
                            }
                        />
                        {event.label}
                    </label>
                ))}
            </div>
            <div className="flex justify-end gap-2">
                <Button variant="ghost" size="sm" onClick={onCancel}>
                    Cancel
                </Button>
                <Button size="sm" onClick={() => onSave(events)}>
                    Save
                </Button>
            </div>
        </>
    );
}
