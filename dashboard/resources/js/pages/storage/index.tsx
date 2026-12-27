import { Head } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/patterns/empty-state';
import { MetaLine } from '@/components/patterns/meta-line';
import { KeepPlace } from '@/components/patterns/keep-place';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { StorageImage } from '@/components/storage/storage-image';
import { Button } from '@/components/ui/button';
import { AddStorageDialog, diskKey } from '@/features/storage/add-storage';
import type { PickedDisk } from '@/features/storage/add-storage';
import { inOrder } from '@/features/storage/format';
import { StorageMovePanel } from '@/features/storage/move-panel';
import {
    BuiltInDiskCard,
    FoundDiskCard,
    StorageCard,
} from '@/features/storage/storage-card';
import { StorageLive } from '@/features/storage/storage-live';
import { StorageTopology } from '@/features/storage/storage-topology';
import { StorageSuggestionList } from '@/features/storage/suggestion';
import { formatBytes, plural } from '@/lib/format';
import { index } from '@/routes/storage';

type PageData = App.Data.Storage.StorageIndexPageData;
type Suggestion = App.Data.Storage.StorageSuggestionData;

const GRID = 'grid gap-4 sm:grid-cols-2 xl:grid-cols-3';

/** Storage (D170): the disks and network storage service data lives on. */
export default function StorageIndex({
    page,
    suggestions,
}: {
    page: PageData;
    /** Deferred. */
    suggestions?: Suggestion[];
}) {
    const [adding, setAdding] = useState(false);
    const busy =
        page.moves.length > 0 ||
        page.storages.some(
            (storage) => storage.status === 'setting_up' || storage.testing,
        );

    return (
        <>
            <Head title="Storage" />
            <StorageLive teamId={page.teamId} busy={busy} late="suggestions" />
            <StorageOverview
                page={page}
                suggestions={suggestions}
                onAdd={() => setAdding(true)}
                add={
                    <AddStorageDialog
                        servers={page.servers}
                        open={adding}
                        onOpenChange={setAdding}
                    />
                }
            />
        </>
    );
}

export function StorageOverview({
    page,
    suggestions = [],
    onAdd,
    add,
}: {
    page: PageData;
    suggestions?: Suggestion[];
    onAdd: () => void;
    add?: React.ReactNode;
}) {
    const [using, setUsing] = useState<PickedDisk | null>(null);
    const usable = page.servers.flatMap((host) =>
        host.found
            .filter((disk) => disk.action !== null)
            .map((disk) => ({ host, disk })),
    );
    const free = [...page.storages, ...page.servers].reduce(
        (sum, item) => sum + (item.freeBytes ?? 0),
        0,
    );
    const total = page.storages.length + page.servers.length;

    return (
        <Page className="gap-12">
            <PageHeader
                title="Storage"
                description={
                    page.servers.length > 0 && (
                        <MetaLine>
                            {plural(total, 'storage')}
                            {free > 0 && `${formatBytes(free)} free`}
                        </MetaLine>
                    )
                }
                actions={
                    page.can.manage &&
                    page.servers.length > 0 && (
                        <Button onClick={onAdd}>
                            <Plus aria-hidden="true" />
                            Add storage
                        </Button>
                    )
                }
            />

            {page.moves.length > 0 && (
                <Section title="Moving now">
                    <div className="grid gap-4 xl:grid-cols-2">
                        {page.moves.map((move) => (
                            <StorageMovePanel
                                key={move.id}
                                move={move}
                                linked
                            />
                        ))}
                    </div>
                </Section>
            )}

            {page.servers.length === 0 ? (
                <EmptyState
                    ghost={<StorageImage type="disk" outline size={176} />}
                    title="No storage yet"
                >
                    Add a server first. Its disk is your first storage.
                </EmptyState>
            ) : (
                <>
                    <div className={GRID}>
                        {inOrder(page).map((item) =>
                            'host' in item ? (
                                <BuiltInDiskCard
                                    key={item.host.id}
                                    host={item.host}
                                />
                            ) : (
                                <StorageCard
                                    key={item.storage.id}
                                    storage={item.storage}
                                />
                            ),
                        )}
                        {usable.map((picked) => (
                            <FoundDiskCard
                                key={`${picked.host.id}-${diskKey(picked.disk)}`}
                                disk={picked.disk}
                                server={picked.host.name}
                                onUse={
                                    page.can.manage
                                        ? () => setUsing(picked)
                                        : undefined
                                }
                            />
                        ))}
                    </div>

                    <KeepPlace>
                        <StorageSuggestionList
                            suggestions={suggestions}
                            prop="suggestions"
                        />
                    </KeepPlace>

                    <StorageTopology
                        storages={page.storages}
                        hosts={page.servers}
                    />
                </>
            )}
            {add}
            <AddStorageDialog
                key={using ? diskKey(using.disk) : 'none'}
                servers={page.servers}
                disk={using}
                open={using !== null}
                onOpenChange={(open) => !open && setUsing(null)}
            />
        </Page>
    );
}

StorageIndex.layout = {
    breadcrumbs: [{ title: 'Storage', href: index() }],
};
