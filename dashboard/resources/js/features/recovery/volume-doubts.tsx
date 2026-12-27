import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { ServiceGlyph } from '@/components/service-glyph';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { PlaceOption } from '@/features/storage/target-option';
import { formatBytes, relativeTime } from '@/lib/format';
import { data as choose } from '@/routes/recovery';

type Doubt = App.Data.Instance.VolumeDoubtData;

/**
 * Data in two places after the dashboard was restored (D170): the backup of
 * the dashboard may be older than the last move. The service waits for the
 * answer.
 */
export function VolumeDoubts({ doubts }: { doubts: Doubt[] }) {
    return (
        <>
            <p className="max-w-[65ch] type-body text-muted-foreground">
                This backup may be older than your last move. Pick the data each
                service should start with. The other one stays as an old copy.
            </p>
            <ul className="flex min-w-0 flex-col gap-4">
                {doubts.map((doubt) => (
                    <VolumeDoubt key={doubt.volume} doubt={doubt} />
                ))}
            </ul>
        </>
    );
}

function VolumeDoubt({ doubt }: { doubt: Doubt }) {
    const [picked, setPicked] = useState<number | null>(null);
    const place = picked === null ? undefined : doubt.places[picked];

    return (
        <li className="min-w-0 rounded-xl border bg-card p-4 shadow-card">
            <Form
                {...choose.form(doubt.volume)}
                transform={() => ({ doubt: place?.id ?? null })}
                options={{ preserveScroll: true }}
                className="flex min-w-0 flex-col gap-4"
            >
                {({ processing, errors }) => (
                    <>
                        <span className="flex min-w-0 items-center gap-2.5">
                            <ServiceGlyph logo={doubt.logo} />
                            <span className="truncate type-body font-medium">
                                {doubt.name}
                            </span>
                        </span>
                        <fieldset className="flex min-w-0 flex-col gap-2.5">
                            <legend className="sr-only">
                                Which data of {doubt.name} is current
                            </legend>
                            {doubt.places.map((option, index) => (
                                <PlaceOption
                                    key={option.id ?? 'known'}
                                    group={doubt.volume}
                                    value={option.id ?? 'known'}
                                    checked={index === picked}
                                    onSelect={() => setPicked(index)}
                                    type={option.type}
                                    server={option.device?.kind}
                                    title={option.name}
                                    badge={
                                        option.id === null
                                            ? 'In this backup'
                                            : null
                                    }
                                    detail={[
                                        option.bytes === null
                                            ? 'Size not known'
                                            : formatBytes(option.bytes),
                                        option.type === 'own'
                                            ? null
                                            : `on ${option.server}`,
                                    ]
                                        .filter(Boolean)
                                        .join(' ')
                                        .concat(
                                            option.lastChangedAt
                                                ? `, last changed ${relativeTime(option.lastChangedAt)}`
                                                : '',
                                        )}
                                />
                            ))}
                        </fieldset>
                        <InputError message={errors.doubt ?? errors.general} />
                        <div>
                            <Button
                                type="submit"
                                disabled={processing || place === undefined}
                            >
                                {processing && <Spinner />}
                                Start with this data
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </li>
    );
}
