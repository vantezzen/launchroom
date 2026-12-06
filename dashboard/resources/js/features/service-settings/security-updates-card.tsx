import { router } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { Switch } from '@/components/ui/switch';
import { requestJson } from '@/lib/http';
import { update as updateSecurityUpdates } from '@/routes/security/updates';
import type { SettingsContext } from './settings-context';

/**
 * Settings → Build → Security updates (D140): fixable vulnerabilities of
 * the app's packages and runtime are patched while it builds, never in the
 * repository. Lives with the build because that is where it acts.
 */
export function SecurityUpdatesCard({ context }: { context: SettingsContext }) {
    const setting = context.settings.securityUpdates;
    const [enabled, setEnabled] = useState(setting?.enabled ?? false);
    const [saving, setSaving] = useState(false);

    if (!setting) {
        return null;
    }

    const change = async (next: boolean) => {
        setSaving(true);
        setEnabled(next);

        try {
            await requestJson(
                'patch',
                updateSecurityUpdates(context.route).url,
                {
                    enabled: next,
                },
            );
            toast.success(
                next
                    ? 'Security updates are on. The next build applies them.'
                    : 'Security updates are off. Builds use your lockfile as it is.',
            );
            router.reload({ only: ['settings'] });
        } catch (error) {
            setEnabled(!next);
            toast.error((error as Error).message);
        } finally {
            setSaving(false);
        }
    };

    const description = setting.dockerfile
        ? 'This app builds with your Dockerfile, which launchroom doesn’t change. Builds without a Dockerfile get security updates.'
        : 'When a dependency or the runtime has a fix on the same major version, launchroom builds with the fixed version and deploys it. Your repository stays as it is.';

    return (
        <SettingsCard
            setting="security-updates"
            title="Security updates"
            footer={
                setting.applied > 0
                    ? `The live build has ${setting.applied === 1 ? 'one security update' : `${setting.applied} security updates`}. The deployment page lists them with the lockfile change to make.`
                    : undefined
            }
        >
            <SettingsRow
                media={
                    <span className="flex size-8 items-center justify-center rounded-lg border bg-recessed text-muted-foreground">
                        <ShieldCheck aria-hidden="true" className="size-4" />
                    </span>
                }
                label="Update vulnerable packages while building"
                description={description}
                htmlFor="security-updates"
            >
                <Switch
                    id="security-updates"
                    checked={enabled}
                    disabled={!context.canUpdate || saving}
                    onCheckedChange={(next) => void change(next)}
                    aria-label="Security updates"
                />
            </SettingsRow>
        </SettingsCard>
    );
}
