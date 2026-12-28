import { Form, Link } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { dismiss } from '@/routes/onboarding/two-factor';
import { edit as security } from '@/routes/security';

/**
 * Get started's two-factor row in the optional group (docs/README D33): recommended for whoever
 * runs the instance or adds a team's servers, never required. "Not now" hides it for this user;
 * Settings → Security keeps offering it.
 */
export function TwoFactorRecommendation({
    scope = 'instance',
}: {
    scope?: App.Enums.Instance.OnboardingScope;
}) {
    return (
        <li
            aria-labelledby="two-factor-recommendation"
            className="flex flex-wrap items-center gap-4 px-5 py-4 sm:flex-nowrap"
        >
            <span className="flex size-8 shrink-0 items-center justify-center rounded-full border text-muted-foreground">
                <ShieldCheck aria-hidden="true" className="size-4" />
            </span>
            <div className="flex min-w-0 flex-1 basis-48 flex-col gap-0.5">
                <h3
                    id="two-factor-recommendation"
                    className="type-body font-medium text-muted-foreground"
                >
                    Add two-factor sign-in
                </h3>
                <p className="type-small text-muted-foreground">
                    {scope === 'team'
                        ? 'Recommended for an account that can add servers.'
                        : 'Recommended for the account that runs this launchroom.'}
                </p>
            </div>
            <div className="flex shrink-0 items-center gap-2 pl-12 sm:pl-0">
                <Form {...dismiss.form()} options={{ preserveScroll: true }}>
                    {({ processing }) => (
                        <Button
                            type="submit"
                            variant="ghost"
                            size="sm"
                            disabled={processing}
                        >
                            Not now
                        </Button>
                    )}
                </Form>
                <Button asChild variant="outline" size="sm">
                    <Link href={security()}>Set up</Link>
                </Button>
            </div>
        </li>
    );
}
