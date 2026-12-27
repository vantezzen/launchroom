import { Head } from '@inertiajs/react';
import { StorageDetail } from '@/features/storage/storage-detail';
import { StorageLive } from '@/features/storage/storage-live';
import { index, show } from '@/routes/storage';

type PageData = App.Data.Storage.StorageShowPageData;

/** One storage (D170): how full it is, who uses it, how fast it is, and its old copies. */
export default function StorageShow({
    page,
    growth,
}: {
    page: PageData;
    /** Deferred. */
    growth?: App.Data.Servers.DiskGrowthData | null;
}) {
    const { storage } = page;
    const busy =
        page.moves.length > 0 ||
        (page.handover !== null && page.handover.phase !== 'ended') ||
        storage.status === 'setting_up' ||
        storage.testing ||
        page.addressChange?.status === 'checking' ||
        page.addressChange?.status === 'stopping' ||
        storage.servers.some((server) => server.connecting) ||
        (storage.status === 'detached' &&
            storage.servers.some((server) => server.inUse));

    return (
        <>
            <Head title={storage.name} />
            <StorageLive teamId={page.teamId} busy={busy} />
            <StorageDetail page={page} growth={growth} />
        </>
    );
}

StorageShow.layout = (props: { page: PageData }) => ({
    breadcrumbs: [
        { title: 'Storage', href: index() },
        { title: props.page.storage.name, href: show(props.page.storage.id) },
    ],
});
