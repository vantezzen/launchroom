import { Head, router } from '@inertiajs/react';
import { FileText, MailX } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Logo } from '@/components/logo';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import {
    LearnMore,
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import { Status } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { ProviderForm } from '@/features/email-settings/provider-form';
import SettingsLayout from '@/features/settings/settings-layout';
import { useFlash } from '@/hooks/use-flash';
import { destroy, test } from '@/routes/email-settings';

type Props = {
    settings: App.Data.Mail.MailSettingsData | null;
    /** What the MAIL_* values in .env set up; null while they set up nothing. */
    environment: App.Data.Mail.EnvironmentMailData | null;
    providers: App.Data.Mail.MailProviderData[];
    testAddress: string;
};

function IconTile({ children }: { children: ReactNode }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-8 items-center justify-center rounded-md border bg-recessed text-muted-foreground [&>svg]:size-4"
        >
            {children}
        </span>
    );
}

/**
 * Settings → Email (D175): what mail goes through now with a test beside
 * it, then the provider form. Settings saved here win over `.env`.
 */
export default function EmailSettings({
    settings,
    environment,
    providers,
    testAddress,
}: Props) {
    const [testing, setTesting] = useState(false);
    const tested = useFlash<{ ok: boolean; message: string }>(
        'emailTestResult',
    );
    const configured = settings !== null || environment !== null;

    const sendTest = () =>
        router.post(
            test().url,
            {},
            {
                preserveScroll: true,
                onStart: () => setTesting(true),
                onFinish: () => setTesting(false),
            },
        );

    const remove = () =>
        new Promise<void>((resolve) => {
            router.delete(destroy().url, {
                preserveScroll: true,
                onFinish: () => resolve(),
            });
        });

    return (
        <>
            <Head title="Email" />

            <SettingsCard
                title="Current setup"
                footer={
                    settings && environment
                        ? 'The MAIL_* values in .env are not used while a provider is set up here.'
                        : environment
                          ? 'A provider saved below replaces the values in .env.'
                          : undefined
                }
            >
                <SettingsRow
                    media={
                        settings ? (
                            <Logo kind={settings.logo} size={32} decorative />
                        ) : (
                            <IconTile>
                                {environment ? <FileText /> : <MailX />}
                            </IconTile>
                        )
                    }
                    label={
                        settings
                            ? settings.providerName
                            : environment
                              ? 'Set in .env'
                              : 'Email isn’t set up'
                    }
                    description={
                        <span className="flex flex-col gap-1 [overflow-wrap:anywhere]">
                            {settings ? (
                                <>
                                    <span>
                                        From {settings.fromName} &lt;
                                        {settings.fromAddress}&gt;
                                    </span>
                                    {settings.lastCheck && (
                                        <span>
                                            {settings.lastCheck.message}
                                        </span>
                                    )}
                                </>
                            ) : environment ? (
                                <span>
                                    {environment.server ?? environment.mailer},
                                    from {environment.fromAddress}
                                </span>
                            ) : (
                                <span>
                                    Invitations, email alerts and password
                                    resets need it.
                                </span>
                            )}
                            {tested && !testing && (
                                <span role="status">
                                    <Status
                                        state={tested.ok ? 'active' : 'failed'}
                                        label={tested.message}
                                    />
                                </span>
                            )}
                        </span>
                    }
                >
                    {configured && (
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={testing}
                            title={`Goes to ${testAddress}`}
                            onClick={sendTest}
                        >
                            {testing && <Spinner />}
                            Send test email
                        </Button>
                    )}
                    {settings && (
                        <ConfirmPopover
                            title={`Remove ${settings.providerName}?`}
                            consequence={
                                environment
                                    ? 'launchroom deletes the saved values and sends through the settings in .env again.'
                                    : 'launchroom deletes the saved values and stops sending email.'
                            }
                            confirmLabel="Remove"
                            tone="destructive"
                            onConfirm={remove}
                        >
                            <Button variant="ghost" size="sm">
                                Remove
                            </Button>
                        </ConfirmPopover>
                    )}
                </SettingsRow>
            </SettingsCard>

            <SettingsCard
                title="Provider"
                description={
                    <>
                        Many hosts block mail sent straight from a server.
                        Resend, Postmark and Amazon SES work there.{' '}
                        <LearnMore page="operations/email" />
                    </>
                }
            >
                <SettingsBody>
                    <ProviderForm
                        key={settings?.provider ?? 'none'}
                        providers={providers}
                        settings={settings}
                    />
                </SettingsBody>
            </SettingsCard>
        </>
    );
}

EmailSettings.layout = SettingsLayout;
