import { router } from '@inertiajs/react';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { Switch } from '@/components/ui/switch';
import { sitePreviews as saveSitePreviews } from '@/routes/system';

/**
 * Settings → System → Site previews (D166): one switch for the whole
 * instance. Applies on change, like the other switches on this page.
 */
export function SitePreviewsSetting({ enabled }: { enabled: boolean }) {
    return (
        <SettingsCard title="Site previews">
            <SettingsRow
                label="Take pictures of live sites"
                htmlFor="site-previews"
                inline
                description="A minute after a deployment goes live, one of your servers opens its home page in a browser and saves a picture for the project and preview cards. Each picture takes a few seconds of CPU and up to 1 GB of memory; small or busy servers skip it."
            >
                <Switch
                    id="site-previews"
                    checked={enabled}
                    onCheckedChange={(next) =>
                        router.put(
                            saveSitePreviews().url,
                            { enabled: next },
                            { preserveScroll: true },
                        )
                    }
                />
            </SettingsRow>
        </SettingsCard>
    );
}
