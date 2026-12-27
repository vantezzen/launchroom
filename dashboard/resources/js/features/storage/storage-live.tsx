import { ChannelEvents } from '@/components/channel-events';
import { useLiveProps } from '@/hooks/use-live-props';
import { liveReload } from '@/lib/live-reload';
import { channelName } from '@/lib/realtime';

/** Keeps a Storage page current: reports and moves of the team, and faster while something runs. */
export function StorageLive({
    teamId,
    busy,
    late,
}: {
    teamId: string;
    busy: boolean;
    /** A slower prop that only changes with a finished move. */
    late?: string;
}) {
    useLiveProps(['page'], { while: busy, everyMs: 4000 });

    return (
        <>
            <ChannelEvents
                channel={channelName('storage', teamId)}
                event="storage.updated"
                pollMs={60_000}
                onEvent={() => liveReload(['page'])}
            />
            <ChannelEvents
                channel={channelName('storage', teamId)}
                event="storage.move_updated"
                pollMs={60_000}
                onEvent={() => liveReload(late ? ['page', late] : ['page'])}
            />
        </>
    );
}
