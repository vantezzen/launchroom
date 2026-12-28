import type { ReactNode } from 'react';
import { Input } from '@/components/ui/input';
import { ScheduleField } from '@/features/service-settings/schedule-field';
import { Field } from './fields';
import { exampleCommand, suggestedSchedule } from './process-value';
import type { ProcessErrors, ProcessValue } from './process-value';

/**
 * Name, command and (cron jobs) schedule of a worker or cron job. Controlled
 * and without submit logic: the Add form and New project's draft share it.
 * `isProcessComplete` says whether it can be sent.
 */
export function ProcessFields({
    value,
    onChange,
    errors = {},
    framework,
    image = false,
    autoFocus = false,
    id = 'process',
    children,
}: {
    value: ProcessValue;
    onChange: (value: ProcessValue) => void;
    errors?: ProcessErrors;
    /** The app's framework or language ("Laravel", "nextjs"), for the example command. */
    framework?: string | null;
    /** It runs a prebuilt image instead of an app built from a repository. */
    image?: boolean;
    autoFocus?: boolean;
    /** Prefix of the field ids, for several on one page. */
    id?: string;
    /** A field drawn beside the name, such as the app it belongs to. */
    children?: ReactNode;
}) {
    const cron = value.kind === 'cron';
    const example = exampleCommand(value.kind, framework);

    const name = (
        <Field id={`${id}-name`} label="Service name" error={errors.name}>
            <Input
                id={`${id}-name`}
                required
                maxLength={63}
                value={value.name}
                onChange={(event) =>
                    onChange({ ...value, name: event.target.value })
                }
            />
        </Field>
    );

    return (
        <div className="flex flex-col gap-6">
            {children ? (
                <div className="grid gap-4 sm:grid-cols-2">
                    {children}
                    {name}
                </div>
            ) : (
                name
            )}
            <Field
                id={`${id}-command`}
                label="Command"
                helper={
                    image
                        ? 'Runs without a shell in a new container of the image, after its entrypoint, like a Compose command.'
                        : 'Runs without a shell.'
                }
                error={errors.command}
            >
                <Input
                    id={`${id}-command`}
                    required
                    autoFocus={autoFocus}
                    spellCheck={false}
                    value={value.command}
                    className="font-mono text-[13px]"
                    placeholder={example}
                    onChange={(event) =>
                        onChange({ ...value, command: event.target.value })
                    }
                />
            </Field>
            {cron && (
                <fieldset className="grid gap-2">
                    <legend className="mb-2 type-label">Schedule</legend>
                    <ScheduleField
                        value={value.schedule}
                        suggested={suggestedSchedule(value.command)}
                        error={errors.schedule}
                        onChange={(schedule) =>
                            onChange({ ...value, schedule })
                        }
                    />
                </fieldset>
            )}
        </div>
    );
}
