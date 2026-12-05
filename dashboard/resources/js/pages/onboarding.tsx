import { Head, router } from '@inertiajs/react';
import { Page } from '@/components/patterns/page';
import { TopBarActions } from '@/components/patterns/top-bar';
import { Button } from '@/components/ui/button';
import { GetStarted } from '@/features/onboarding/get-started';
import { useLiveProps } from '@/hooks/use-live-props';
import onboardingRoutes from '@/routes/onboarding';

type Onboarding = App.Data.Instance.OnboardingData;

function update(data: Record<string, string | boolean>) {
    router.patch(onboardingRoutes.update().url, data, {
        preserveScroll: true,
        preserveState: true,
    });
}

/**
 * The top bar's one button (D109). With steps left it only stops the
 * redirect after sign-in; once nothing but skipped steps is left it takes
 * Get started out of the sidebar. Complete, the entry leaves by itself.
 */
function DismissButton({
    progress,
}: {
    progress: App.Data.Instance.OnboardingProgressData;
}) {
    if (progress.complete) {
        return null;
    }

    const label = progress.settled
        ? progress.dismissed
            ? 'Show in sidebar'
            : 'Remove from sidebar'
        : progress.dismissed
          ? 'Show after sign-in'
          : 'Hide for now';

    return (
        <Button
            variant="ghost"
            size="sm"
            onClick={() => update({ dismissed: !progress.dismissed })}
        >
            {label}
        </Button>
    );
}

/**
 * Get started (`/onboarding`, docs/08 §3.1): the checklist (GetStarted),
 * refreshed while the server connects or the first deploy runs, with the
 * top bar's hide button.
 */
export default function OnboardingPage({
    onboarding,
    githubManifest = null,
    githubWebhookUrl = '',
    githubWebhookReachable = true,
}: {
    onboarding: Onboarding;
    githubManifest?: App.Data.Git.ManifestRedirectData | null;
    githubWebhookUrl?: string;
    githubWebhookReachable?: boolean;
}) {
    const waitingForServer = onboarding.server?.status !== 'online';
    const deploying = onboarding.firstApp?.state === 'deploying';

    // "Waiting for this server" and the first deploy update by themselves.
    useLiveProps(['onboarding'], {
        while: waitingForServer || deploying,
        everyMs: deploying ? 3000 : 5000,
    });

    return (
        <>
            <Head title="Get started" />

            <TopBarActions>
                <DismissButton progress={onboarding.progress} />
            </TopBarActions>

            <Page size="narrow" className="gap-8">
                <GetStarted
                    onboarding={onboarding}
                    githubManifest={githubManifest}
                    githubWebhookUrl={githubWebhookUrl}
                    githubWebhookReachable={githubWebhookReachable}
                />
            </Page>
        </>
    );
}

OnboardingPage.layout = {
    breadcrumbs: [{ title: 'Get started', href: onboardingRoutes.show() }],
};
