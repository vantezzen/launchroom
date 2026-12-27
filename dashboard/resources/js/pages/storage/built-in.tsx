import { Head } from '@inertiajs/react';
import { BuiltInDisk } from '@/features/storage/built-in-disk';
import { StorageLive } from '@/features/storage/storage-live';
import { index } from '@/routes/storage';
import { show } from '@/routes/storage/servers';

type PageData = App.Data.Storage.BuiltInDiskPageData;

/** A server's built-in disk (D170): how full it is, by what, and how fast it is. */
export default function StorageBuiltIn({
    page,
    suggestions,
    growth,
}: {
    page: PageData;
    /** Deferred. */
    suggestions?: App.Data.Storage.StorageSuggestionData[];
    /** Deferred. */
    growth?: App.Data.Servers.DiskGrowthData | null;
}) {
    const cleaning = page.disk.cleanupTask?.status;

    return (
        <>
            <Head title={`${page.host.name}, built-in disk`} />
            <StorageLive
                teamId={page.teamId}
                busy={
                    page.moves.length > 0 ||
                    page.testing ||
                    cleaning === 'pending' ||
                    cleaning === 'leased'
                }
                late="suggestions"
            />
            <BuiltInDisk
                page={page}
                suggestions={suggestions}
                growth={growth}
            />
        </>
    );
}

StorageBuiltIn.layout = (props: { page: PageData }) => ({
    breadcrumbs: [
        { title: 'Storage', href: index() },
        { title: props.page.host.name, href: show(props.page.host.id) },
    ],
});
