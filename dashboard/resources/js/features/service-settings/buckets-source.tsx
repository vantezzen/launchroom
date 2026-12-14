import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { ServiceGlyph } from '@/components/service-glyph';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { BucketList, bucketsValid } from '@/features/buckets/bucket-list';
import { CopyCard } from '@/features/buckets/copy-card';
import { StorageCard } from '@/features/buckets/storage-card';
import type { BucketRow } from '@/features/buckets/bucket-list';
import services from '@/routes/projects/services';
import { SaveRow, SettingsPage } from './section';
import type { SettingsContext } from './settings-context';

/**
 * A Bucket service's source (D144): its storage engine and the buckets
 * launchroom creates. The list is the same in every environment and goes
 * out with the next deploy; a bucket taken off the list keeps its files.
 */
export function BucketsSource({ context }: { context: SettingsContext }) {
    const { settings, canUpdate, node } = context;
    const source = settings.source;
    const form = useForm<{ buckets: BucketRow[] }>({
        buckets: source.buckets.map((bucket) => ({
            name: bucket.name,
            public: bucket.public,
        })),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.patch(services.buckets(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <SettingsPage
            title="Source"
            description="S3-compatible storage. Every environment gets the same buckets, each with its own files."
        >
            <div className="flex flex-wrap items-center gap-4 rounded-xl border bg-card p-5 shadow-card">
                <ServiceGlyph logo={node.logo} size="lg" />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <span className="truncate type-mono text-[15px] font-medium">
                        {source.storageEngine ?? 'versitygw'} {source.version}
                    </span>
                    <span className="type-small text-muted-foreground">
                        {settings.storage?.storage.provider
                            ? `Here the files live at ${settings.storage.storage.provider === 'other' ? 'a provider' : settings.storage.storage.label}: nothing runs on your server.`
                            : 'Files live on the service’s volume, so volume backups and exports cover them.'}
                    </span>
                </div>
            </div>
            {settings.storage && (
                <StorageCard
                    settings={settings.storage}
                    route={context.route}
                />
            )}
            {settings.storage?.copy && (
                <CopyCard
                    settings={settings.storage.copy}
                    route={context.route}
                />
            )}
            <form onSubmit={submit} className="flex flex-col gap-8">
                <SettingsCard setting="buckets" title="Buckets">
                    <div className="px-5 py-4">
                        <BucketList
                            idPrefix="settings-bucket"
                            value={form.data.buckets}
                            onChange={(next) => form.setData('buckets', next)}
                            errors={form.errors as Record<string, string>}
                            disabled={!canUpdate}
                        />
                    </div>
                </SettingsCard>
                <SettingsCard>
                    <SettingsRow
                        label="Removing a bucket keeps its files"
                        description="launchroom stops managing it but never deletes a bucket or its files."
                    />
                    <SettingsRow
                        label="Apps connect on the private network"
                        description="A connection gives an app S3_ENDPOINT, S3_BUCKET, S3_REGION and the keys, plus the AWS_ names the AWS SDKs read. The names stay the same when the files live at a provider."
                    />
                </SettingsCard>
                {canUpdate && (
                    <SaveRow
                        dirty={form.isDirty && bucketsValid(form.data.buckets)}
                        processing={form.processing}
                        onReset={() => form.reset()}
                        stages="restart"
                        fields={form.data}
                    />
                )}
            </form>
        </SettingsPage>
    );
}
