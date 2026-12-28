import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { BucketList, bucketsValid } from '@/features/buckets/bucket-list';
import type { BucketRow } from '@/features/buckets/bucket-list';
import { StoragePicker } from '@/features/storage/storage-picker';
import { ConnectTo } from './connect-to';
import type { Consumer } from './connect-to';
import { Field } from './fields';
import type { SubmitService } from './types';

/**
 * A Bucket service (D144): S3-compatible storage on its own volume with
 * the buckets launchroom creates. Keys are generated per environment.
 */
export function BucketForm({
    submit,
    processing,
    errors,
    consumers = [],
}: {
    submit: SubmitService;
    processing: boolean;
    errors: Record<string, string>;
    /** Services that can use the new bucket ("Connect it to…"). */
    consumers?: Consumer[];
}) {
    const [connectTo, setConnectTo] = useState<string[]>(() =>
        consumers.length === 1 ? [consumers[0].id] : [],
    );
    const [name, setName] = useState('storage');
    const [buckets, setBuckets] = useState<BucketRow[]>([
        { name: 'uploads', public: false },
    ]);

    const [storage, setStorage] = useState<string | null>(null);

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();
        submit({
            kind: 'bucket',
            name,
            buckets,
            connectTo: connectTo.length > 0 ? connectTo : undefined,
            storage: storage ?? undefined,
        });
    };

    return (
        <form onSubmit={onSubmit} className="flex flex-col gap-6">
            <Field
                id="add-bucket-name"
                label="Service name"
                error={errors.name}
            >
                <Input
                    id="add-bucket-name"
                    required
                    autoFocus
                    maxLength={63}
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                />
            </Field>
            <fieldset className="grid gap-2">
                <legend className="mb-2 type-label">Buckets</legend>
                <BucketList
                    idPrefix="add-bucket"
                    value={buckets}
                    onChange={setBuckets}
                    errors={errors}
                />
            </fieldset>
            <StoragePicker
                kind="bucket"
                value={storage}
                onChange={setStorage}
                error={errors.storage}
            />
            <ConnectTo
                consumers={consumers}
                value={connectTo}
                onChange={setConnectTo}
                helper="The services you pick get S3_ENDPOINT, S3_BUCKET and the keys with the next deploy."
                errors={errors}
            />
            <p className="max-w-[60ch] type-small text-muted-foreground">
                Keys are generated per environment and stored as secrets.
                {consumers.length > 0
                    ? ' You can connect more services on the canvas later.'
                    : ' Connect a service to it on the canvas to give it S3_ENDPOINT, S3_BUCKET and the keys.'}
            </p>
            <div className="flex justify-end">
                <Button
                    type="submit"
                    disabled={
                        processing || name === '' || !bucketsValid(buckets)
                    }
                >
                    Add bucket
                </Button>
            </div>
        </form>
    );
}
