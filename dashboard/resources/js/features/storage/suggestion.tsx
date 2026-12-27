import { Link } from '@inertiajs/react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { HardDrive } from 'lucide-react';
import { useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { requestJson } from '@/lib/http';
import { dismiss, show } from '@/routes/services/storage-suggestion';
import { hosts as hostsRoute } from '@/routes/storage';
import { AddStorageDialog } from './add-storage';
import { MoveStorageDialog } from './move-dialog';
import { useStorageAction } from './request';

type Suggestion = App.Data.Storage.StorageSuggestionData;

/**
 * What to do about a service that fills up its disk (D170). It opens the
 * move dialog or "Add storage" with its values; nothing moves by itself.
 */
export function StorageSuggestion({
    suggestion,
    prop,
    onDismissed,
}: {
    suggestion: Suggestion;
    /** The page prop it came with, to load again when it is dismissed. */
    prop?: string;
    onDismissed?: () => void;
}) {
    const [open, setOpen] = useState<'move' | 'add' | null>(null);
    const { busy, run } = useStorageAction();
    const adds =
        suggestion.sizeBytes !== null && suggestion.unavailable === null;
    const hosts = useQuery({
        queryKey: ['storage-hosts'],
        queryFn: ({ signal }) =>
            requestJson<App.Data.Storage.StorageHostData[]>(
                'get',
                hostsRoute().url,
                undefined,
                signal,
            ),
        enabled: open === 'add',
        staleTime: 0,
        gcTime: 0,
    });

    const maintenance = suggestion.maintenanceHref && (
        <Button
            asChild
            size="sm"
            variant={suggestion.kind === 'clean_up' ? 'outline' : 'ghost'}
        >
            <Link href={suggestion.maintenanceHref}>Open Maintenance</Link>
        </Button>
    );

    return (
        <>
            <Callout
                title={suggestion.title}
                icon={<HardDrive />}
                actions={
                    <>
                        {suggestion.kind === 'clean_up' && maintenance}
                        {adds && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={hosts.isFetching}
                                onClick={() => setOpen('add')}
                            >
                                {hosts.isFetching && <Spinner />}
                                Add storage
                            </Button>
                        )}
                        {suggestion.target && (
                            <Button
                                size="sm"
                                variant={
                                    suggestion.kind === 'move'
                                        ? 'outline'
                                        : 'ghost'
                                }
                                onClick={() => setOpen('move')}
                            >
                                Move to {suggestion.targetName}
                                {suggestion.kind === 'unsuitable' && ' anyway'}
                            </Button>
                        )}
                        {suggestion.kind !== 'clean_up' && maintenance}
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={busy}
                            aria-label={`Dismiss: ${suggestion.title}`}
                            onClick={() =>
                                run(
                                    dismiss(suggestion.instanceId),
                                    {},
                                    onDismissed,
                                    prop ? [prop] : [],
                                )
                            }
                        >
                            Dismiss
                        </Button>
                    </>
                }
            >
                <p>{suggestion.text}</p>
                {suggestion.unavailable && <p>{suggestion.unavailable}.</p>}
                {hosts.isError && (
                    <p role="alert">
                        The disks couldn’t be read. Try again in a moment.
                    </p>
                )}
                {suggestion.guide && (
                    <p>
                        <LearnMore page={suggestion.guide}>
                            {suggestion.guideProvider
                                ? `How to add a disk at ${suggestion.guideProvider}`
                                : 'How to add a disk'}
                        </LearnMore>
                    </p>
                )}
            </Callout>
            {suggestion.target && (
                <MoveStorageDialog
                    instanceId={suggestion.instanceId}
                    service={suggestion.service}
                    target={suggestion.target}
                    only={suggestion.volumes}
                    open={open === 'move'}
                    onOpenChange={(next) => setOpen(next ? 'move' : null)}
                />
            )}
            {open === 'add' && hosts.data && (
                <AddStorageDialog
                    servers={hosts.data.filter(
                        (host) => host.id === suggestion.serverId,
                    )}
                    open
                    onOpenChange={(next) => !next && setOpen(null)}
                />
            )}
        </>
    );
}

export function StorageSuggestionList({
    suggestions = [],
    prop,
}: {
    /** Undefined until the deferred prop is there. */
    suggestions?: Suggestion[];
    prop: string;
}) {
    return suggestions.length === 0 ? null : (
        <div className="flex flex-col gap-3">
            {suggestions.map((suggestion) => (
                <StorageSuggestion
                    key={suggestion.instanceId}
                    suggestion={suggestion}
                    prop={prop}
                />
            ))}
        </div>
    );
}

/** For a service's settings: asked for when its Volumes page opens. */
export function ServiceStorageSuggestion({
    instanceId,
}: {
    instanceId: string;
}) {
    const queryClient = useQueryClient();
    const queryKey = ['storage-suggestion', instanceId];
    const { data } = useQuery({
        queryKey,
        queryFn: ({ signal }) =>
            requestJson<{ suggestion: Suggestion | null }>(
                'get',
                show(instanceId).url,
                undefined,
                signal,
            ),
        staleTime: 0,
        retry: false,
    });

    return data?.suggestion ? (
        <StorageSuggestion
            suggestion={data.suggestion}
            onDismissed={() =>
                queryClient.setQueryData(queryKey, { suggestion: null })
            }
        />
    ) : null;
}
