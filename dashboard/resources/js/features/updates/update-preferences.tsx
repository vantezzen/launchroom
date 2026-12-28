import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { TimeRangeSelect } from '@/components/charts/time-range-select';
import { Switch } from '@/components/ui/switch';
import { index as backupSettings } from '@/routes/backups';
import { preferences as savePreferences } from '@/routes/updates';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';

type Channel = 'stable' | 'beta';
type Preferences = App.Data.Updates.UpdatePreferencesData;

const hour = (h: number): string =>
    h === 0
        ? 'midnight'
        : h === 12
          ? 'noon'
          : h < 12
            ? `${h} am`
            : `${h - 12} pm`;

function channelOf(preferences: Preferences): Channel {
    return preferences.channel === 'beta' ? 'beta' : 'stable';
}

function useSavePreferences() {
    const [error, setError] = useState<string | null>(null);

    return {
        error,
        save: (next: { channel: Channel; autoUpdate: boolean }) =>
            router.put(savePreferences().url, next, {
                preserveScroll: true,
                onError: (errors) =>
                    setError(errors.autoUpdate ?? errors.channel ?? null),
                onSuccess: () => setError(null),
            }),
    };
}

/** "between 2 am and 5 am (Europe/Berlin)" */
export function updateWindow(preferences: Preferences): string {
    const zone = preferences.timezone.replace(/_/g, ' ');

    return `between ${hour(preferences.windowStart)} and ${hour(preferences.windowEnd)} (${zone})`;
}

function InputErrorRow({ message }: { message: string | null }) {
    return message === null ? null : (
        <div className="px-5 pb-4">
            <InputError message={message} />
        </div>
    );
}

/**
 * The automatic updates switch: on Settings → Updates and in Get started's
 * backups step (D181). It needs a backup of launchroom.
 */
export function AutoUpdateRow({
    preferences,
    media,
    className,
}: {
    preferences: Preferences;
    media?: ReactNode;
    className?: string;
}) {
    const { error, save } = useSavePreferences();

    return (
        <>
            <SettingsRow
                label="Install updates automatically"
                htmlFor="auto-update"
                inline
                media={media}
                className={className}
                description={
                    preferences.canAutoUpdate || preferences.autoUpdate ? (
                        `B${updateWindow(preferences).slice(1)}, after a backup. If an update fails, it isn’t retried automatically.`
                    ) : (
                        <>
                            Needs a backup of launchroom first.{' '}
                            <Link
                                href={`${backupSettings().url}#setup`}
                                className="text-signal underline-offset-4 hover:underline"
                            >
                                Set one up
                            </Link>
                        </>
                    )
                }
            >
                <Switch
                    id="auto-update"
                    checked={preferences.autoUpdate}
                    disabled={
                        !preferences.canAutoUpdate && !preferences.autoUpdate
                    }
                    onCheckedChange={(autoUpdate) =>
                        save({ channel: channelOf(preferences), autoUpdate })
                    }
                />
            </SettingsRow>
            <InputErrorRow message={error} />
        </>
    );
}

/**
 * "Update settings" (docs/11 §4): the channel and opt-in automatic
 * updates. Both apply on change (their own action, design-system §13.9);
 * the server asks for the password first when it wasn't confirmed lately.
 */
export function UpdatePreferences({
    preferences,
}: {
    preferences: App.Data.Updates.UpdatePreferencesData;
}) {
    const channel = channelOf(preferences);
    const { error, save } = useSavePreferences();

    return (
        <SettingsCard
            title="Update settings"
            footer="Your apps keep running during updates. Servers update after the dashboard."
        >
            <SettingsRow
                label="Channel"
                description={
                    channel === 'beta'
                        ? 'Earlier releases that may be less stable.'
                        : 'Releases once they are ready. Recommended for most installs.'
                }
            >
                <TimeRangeSelect<Channel>
                    label="Update channel"
                    value={channel}
                    options={[
                        { value: 'stable', label: 'Stable' },
                        { value: 'beta', label: 'Beta' },
                    ]}
                    onChange={(value) =>
                        value !== channel &&
                        save({
                            channel: value,
                            autoUpdate: preferences.autoUpdate,
                        })
                    }
                />
            </SettingsRow>
            <AutoUpdateRow preferences={preferences} />
            <InputErrorRow message={error} />
        </SettingsCard>
    );
}
