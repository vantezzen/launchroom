import { useQuery } from '@tanstack/react-query';
import { useId } from 'react';
import InputError from '@/components/input-error';
import { requestJson } from '@/lib/http';
import { choices as choicesRoute } from '@/routes/storage';
import { freeText, PlaceOption } from './target-option';

type Choice = App.Data.Storage.StorageChoiceData;

/**
 * Where a new service keeps its data (D170). Shows nothing until a server of
 * the team has more than its built-in disk, so most teams never see it.
 */
export function StoragePicker({
    kind,
    value,
    onChange,
    error,
    server = null,
}: {
    kind: App.Enums.ServiceKind;
    /** A storage's id; null leaves it to the first deploy. */
    value: string | null;
    onChange: (storage: string | null) => void;
    error?: string;
    /** The server the service is on already: only its storages can be picked. */
    server?: string | null;
}) {
    const { data = [] } = useQuery({
        queryKey: ['storage-choices', kind],
        queryFn: ({ signal }) =>
            requestJson<Choice[]>(
                'get',
                choicesRoute({ query: { kind } }).url,
                undefined,
                signal,
            ),
        staleTime: 30_000,
    });
    const choices = server
        ? data.filter((choice) => choice.server === server)
        : data;

    return (
        <StorageOptions
            choices={choices}
            value={value}
            onChange={onChange}
            error={error}
            server={server}
        />
    );
}

export function StorageOptions({
    choices,
    value,
    onChange,
    error,
    server = null,
}: {
    choices: Choice[];
    value: string | null;
    onChange: (storage: string | null) => void;
    error?: string;
    server?: string | null;
}) {
    const group = useId();
    const chosen = choices.find((choice) => choice.id === value);

    if (choices.length === 0) {
        return <InputError message={error} />;
    }

    return (
        <fieldset className="flex min-w-0 flex-col gap-2.5">
            <legend className="mb-2.5 type-label">Storage</legend>
            <PlaceOption
                group={group}
                value="own"
                checked={value === null}
                onSelect={() => onChange(null)}
                type="own"
                title={
                    server
                        ? `${server}’s built-in disk`
                        : 'The server’s built-in disk'
                }
                detail={
                    server
                        ? 'Next to its other data'
                        : 'On the server the first deploy picks'
                }
            />
            {choices.map(({ id, server: on, target }) => (
                <PlaceOption
                    key={id}
                    group={group}
                    value={id}
                    checked={id === value}
                    onSelect={() => onChange(id)}
                    type={target.place.type}
                    title={target.place.name}
                    detail={`${freeText(target.place)} on ${on}`}
                    speed={target.place.speed}
                    refusal={target.refusal}
                />
            ))}
            {chosen && chosen.target.warnings.length > 0 && (
                <p className="type-small text-status-progress">
                    {chosen.target.warnings.join(' ')}
                </p>
            )}
            <InputError message={error} />
        </fieldset>
    );
}
