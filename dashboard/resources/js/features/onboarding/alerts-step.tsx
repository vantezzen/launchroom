import { useState } from 'react';
import { CopyValue } from '@/components/copy-value';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { AddChannel } from '@/features/alerts/add-channel';
import { ChannelRow } from '@/features/alerts/channel-row';
import type { TestResult } from '@/features/alerts/channel-row';
import {
    DashboardDownRow,
    OutsideMonitor,
} from '@/features/alerts/outage-coverage';
import { ProviderForm } from '@/features/email-settings/provider-form';
import { useFlash } from '@/hooks/use-flash';

type Alerts = App.Data.Instance.OnboardingAlertsData;

/** Channels shown before the rest is left to Settings. */
const SHOWN = 3;

/** The channel the servers use while the dashboard is down, else the first that works. */
function mainChannel(alerts: Alerts) {
    return (
        alerts.channels.find((channel) => channel.fallback) ??
        alerts.channels.find(
            (channel) =>
                channel.enabled &&
                channel.lastDeliveryOk === true &&
                channel.canManage,
        )
    );
}

/** Email is chosen before this launchroom can send any. */
function EmailSetup({ alerts }: { alerts: Alerts }) {
    if (!alerts.canSetUpEmail) {
        return (
            <p className="type-body text-muted-foreground">
                This launchroom can’t send email yet. An owner of it can set
                that up in Settings → Email. The other channels work now.
            </p>
        );
    }

    return (
        <div className="flex animate-enter flex-col gap-4 border-t pt-5">
            <div className="flex flex-col gap-0.5">
                <h3 className="type-label">Email provider</h3>
                <p className="type-small text-muted-foreground">
                    launchroom also sends invitations and password resets
                    through it. Many hosts block mail sent straight from a
                    server. Resend, Postmark and Amazon SES work there.{' '}
                    <LearnMore page="operations/email" />
                </p>
            </div>
            <ProviderForm providers={alerts.mailProviders} settings={null} />
        </div>
    );
}

/**
 * Get started's alerts step (D181): choose where problems are sent, which
 * sends a test at once, then what happens when the dashboard or its server
 * is down. It stays open after the test, so its answer and a webhook's
 * signing secret can be read.
 */
export function AlertsStep({
    alerts,
    done,
    onContinue,
}: {
    alerts: Alerts;
    done: boolean;
    onContinue: () => void;
}) {
    const [kind, setKind] = useState<App.Enums.Alerts.AlertChannelKind | null>(
        null,
    );
    const tested = useFlash<TestResult>('alertTestResult');
    const secret = useFlash<{ channel: string; secret: string }>(
        'alertSigningSecret',
    );

    if (alerts.channels.length === 0) {
        return alerts.canManage ? (
            <AddChannel
                kind={kind}
                onKindChange={setKind}
                defaultEmail={alerts.defaultEmail}
                mailConfigured={alerts.mailConfigured}
                canSetUpEmail={alerts.canSetUpEmail}
                emailSetup={<EmailSetup alerts={alerts} />}
                sendTest
            />
        ) : (
            <p className="type-body text-muted-foreground">
                An owner or admin of this team can add a notification channel.
            </p>
        );
    }

    const main = mainChannel(alerts);
    const { outage } = alerts;

    return (
        <>
            <div className="divide-y rounded-lg border">
                {alerts.channels.slice(0, SHOWN).map((channel) => (
                    <ChannelRow
                        key={channel.id}
                        channel={channel}
                        highlight={!done}
                        noEmail={
                            channel.kind === 'email' && !alerts.mailConfigured
                                ? { canSetUp: alerts.canSetUpEmail }
                                : null
                        }
                        testResult={
                            tested?.channel === channel.id ? tested : null
                        }
                    />
                ))}
                {secret && (
                    <div className="flex flex-col gap-2 px-5 py-4">
                        <p className="type-small text-muted-foreground">
                            Signing secret. Store it in your receiver now, it
                            isn’t shown again.
                        </p>
                        <CopyValue
                            value={secret.secret}
                            label="signing secret"
                        />
                    </div>
                )}
                {done && outage && main && (
                    <DashboardDownRow outage={outage} channel={main} />
                )}
                {done && outage && outage.outsideServerName === null && (
                    <OutsideMonitor outage={outage} />
                )}
            </div>
            {done && (
                <div>
                    <Button onClick={onContinue}>Continue</Button>
                </div>
            )}
        </>
    );
}
