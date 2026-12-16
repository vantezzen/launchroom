import { Head, router, usePage } from '@inertiajs/react';
import { AppWindow, CircleCheck, CircleX, Globe, Laptop } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    SignInChoices,
    useSignInForm,
} from '@/features/api-tokens/sign-in-choices';
import { AuthFrame } from '@/features/auth/auth-frame';
import { noLayout } from '@/lib/pages';
import { approve, deny } from '@/routes/oauth';

type Props = {
    app: App.Data.OAuth.AppSignInData | null;
    /** Why this sign-in can't go on; set when `app` is null. */
    problem: string | null;
    teamOptions: App.Data.Api.ApiTeamOptionData[];
    lifetimes: number[];
    defaultLifetime: number;
};

/**
 * "Connect Claude Code to launchroom?" (docs/16 §7.7): an AI app's sign-in
 * to the MCP server. The person sees where the answer goes, the one thing
 * about the app launchroom can check, and picks team, access and lifetime.
 */
export default function AuthorizeApp({ app, problem, ...options }: Props) {
    if (app === null) {
        return (
            <Outcome
                title="This sign-in can't continue"
                icon={
                    <CircleX
                        className="size-6 text-muted-foreground"
                        aria-hidden="true"
                    />
                }
            >
                {problem}
            </Outcome>
        );
    }

    return <Approve app={app} {...options} />;
}

function Outcome({
    icon,
    title,
    children,
}: {
    icon: ReactNode;
    title: string;
    children: ReactNode;
}) {
    return (
        <>
            <Head title="Connect an app" />
            <AuthFrame
                title={title}
                description={children}
                media={
                    <span className="flex size-12 items-center justify-center rounded-xl bg-recessed">
                        {icon}
                    </span>
                }
            >
                <span />
            </AuthFrame>
        </>
    );
}

/** Where the answer goes, in words a person can check. */
function Destination({ app }: { app: App.Data.OAuth.AppSignInData }) {
    const [Icon, text] = app.returnsToThisComputer
        ? [Laptop, <>An app on this computer</>]
        : app.returnsToHost !== null
          ? [Globe, <>{app.returnsToHost}</>]
          : [AppWindow, <>The app that opens {app.returnsToScheme}:// links</>];

    return (
        <span className="flex min-w-0 items-center gap-2 type-label">
            <Icon
                className="size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
            <span className="min-w-0 break-words">{text}</span>
        </span>
    );
}

function Approve({
    app,
    teamOptions: teams,
    lifetimes,
    defaultLifetime,
}: Omit<Props, 'app' | 'problem'> & { app: App.Data.OAuth.AppSignInData }) {
    // The request itself stays in the URL and is checked again on submit.
    const query = usePage().url.replace(/^[^?]*/, '');
    const form = useSignInForm(teams, app.suggestedAbilities, defaultLifetime);
    const [denying, setDenying] = useState(false);
    // An app's own URL scheme leaves this page open behind it.
    const [handedOver, setHandedOver] = useState(false);

    if (handedOver) {
        return (
            <Outcome
                title={`Go back to ${app.name}`}
                icon={
                    <CircleCheck
                        className="size-6 text-status-ok"
                        aria-hidden="true"
                    />
                }
            >
                You can close this page. Connected apps are listed on the MCP
                page in the sidebar.
            </Outcome>
        );
    }

    const submit = (event: FormEvent) => {
        event.preventDefault();
        let refused = false;
        form.post(approve().url + query, {
            onError: () => {
                refused = true;
            },
            onFinish: () => {
                setHandedOver(!refused && app.returnsToScheme !== null);
            },
        });
    };

    return (
        <>
            <Head title={`Connect ${app.name}`} />
            <AuthFrame
                title={`Connect ${app.name} to launchroom?`}
                description="It will act as you, with the access you choose here."
                className="max-w-[440px]"
                footer="You can disconnect it any time on the MCP page."
            >
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col gap-2 rounded-xl border bg-card px-5 py-4 shadow-card">
                        <span className="type-small text-muted-foreground">
                            Gives access to
                        </span>
                        <Destination app={app} />
                        <p className="type-small text-muted-foreground">
                            {app.publishedBy !== null ? (
                                <>
                                    {app.publishedBy} describes this app as “
                                    {app.name}”. Continue only if you started
                                    this yourself.
                                </>
                            ) : (
                                <>
                                    The app calls itself “{app.name}”, and
                                    launchroom can't check that. Continue only
                                    if you started this yourself.
                                </>
                            )}
                        </p>
                    </div>

                    <SignInChoices
                        form={form}
                        teams={teams}
                        lifetimes={lifetimes}
                        suggested={app.suggestedAbilities}
                        asker="The app"
                        requested={app.requestedAbilities}
                    />

                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={form.processing || denying}
                            onClick={() => {
                                setDenying(true);
                                router.post(
                                    deny().url + query,
                                    {},
                                    { onFinish: () => setDenying(false) },
                                );
                            }}
                        >
                            Deny
                        </Button>
                        <Button
                            type="submit"
                            disabled={form.processing || denying}
                        >
                            {form.processing && <Spinner />}
                            Connect
                        </Button>
                    </div>
                </form>
            </AuthFrame>
        </>
    );
}

AuthorizeApp.layout = noLayout;
