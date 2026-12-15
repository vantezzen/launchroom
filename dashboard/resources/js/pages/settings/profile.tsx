import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/features/account/delete-user';
import InputError from '@/components/input-error';
import { UnsavedBar } from '@/components/patterns/unsaved-bar';
import { Status } from '@/components/status';
import { Input } from '@/components/ui/input';
import { send } from '@/routes/verification';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import SettingsLayout from '@/features/settings/settings-layout';

/**
 * Settings → Profile: name and email as rows; changes show the floating
 * unsaved bar instead of a Save button. Changing the email asks for the
 * current password in place, and the new address only takes over once the
 * link sent to it is opened (the current one keeps signing in until then).
 */
export default function Profile({
    mustVerifyEmail,
    status,
    pendingEmail,
    mailConfigured,
}: {
    mustVerifyEmail: boolean;
    status?: string;
    pendingEmail: string | null;
    mailConfigured: boolean;
}) {
    const { auth } = usePage().props;
    const form = useForm({
        name: auth.user?.name ?? '',
        email: auth.user?.email ?? '',
        current_password: '',
    });
    const emailChanged =
        form.data.email.trim().toLowerCase() !==
        (auth.user?.email ?? '').toLowerCase();
    // Sending the current address again drops the pending change.
    const keepCurrentEmail = () =>
        router.patch(
            ProfileController.update().url,
            { name: auth.user?.name ?? '', email: auth.user?.email ?? '' },
            { preserveScroll: true },
        );

    const save = () =>
        form.patch(ProfileController.update().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                // A new address only waits for confirmation: the field goes
                // back to the address that still signs in.
                const email = page.props.auth.user?.email ?? form.data.email;

                form.setData({
                    name: form.data.name,
                    email,
                    current_password: '',
                });
                form.setDefaults({
                    name: form.data.name,
                    email,
                    current_password: '',
                });
            },
        });

    return (
        <>
            <Head title="Profile" />

            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    save();
                }}
            >
                <SettingsCard title="Account">
                    <SettingsRow
                        setting="name"
                        label="Name"
                        description="Shown on deploys and in activity."
                        htmlFor="name"
                    >
                        <div className="flex w-full flex-col gap-1 sm:w-72">
                            <Input
                                id="name"
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                required
                                autoComplete="name"
                            />
                            <InputError message={form.errors.name} />
                        </div>
                    </SettingsRow>
                    <SettingsRow
                        setting="email"
                        label="Email"
                        description={
                            mustVerifyEmail &&
                            auth.user?.emailVerified === false ? (
                                <span className="flex flex-col gap-1">
                                    <Status
                                        state="warning"
                                        label="Not verified yet"
                                    />
                                    <Link
                                        href={send()}
                                        as="button"
                                        className="w-fit text-signal underline-offset-4 hover:underline"
                                    >
                                        Send the verification email again
                                    </Link>
                                    {status === 'verification-link-sent' && (
                                        <span>A new link is on its way.</span>
                                    )}
                                </span>
                            ) : pendingEmail !== null ? (
                                <span className="flex flex-col gap-1">
                                    <Status
                                        state="idle"
                                        label={`Waiting for ${pendingEmail}`}
                                    />
                                    <span>
                                        Open the link we sent there. Until then
                                        you sign in with your current address.
                                    </span>
                                    <button
                                        type="button"
                                        className="w-fit text-signal underline-offset-4 hover:underline"
                                        onClick={keepCurrentEmail}
                                    >
                                        Keep the current address
                                    </button>
                                </span>
                            ) : mailConfigured ? (
                                'For sign-in, invitations and alerts.'
                            ) : (
                                'For sign-in, invitations and alerts. Changing it needs mail to be set up, so the new address can be confirmed.'
                            )
                        }
                        htmlFor="email"
                        align="start"
                    >
                        <div className="flex w-full flex-col gap-1 sm:w-72">
                            <Input
                                id="email"
                                type="email"
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
                                }
                                required
                                autoComplete="username"
                            />
                            <InputError message={form.errors.email} />
                        </div>
                    </SettingsRow>
                    {emailChanged && (
                        <SettingsRow
                            label="Current password"
                            description="Needed to change your email."
                            htmlFor="current_password"
                        >
                            <div className="flex w-full flex-col gap-1 sm:w-72">
                                <Input
                                    id="current_password"
                                    type="password"
                                    value={form.data.current_password}
                                    onChange={(event) =>
                                        form.setData(
                                            'current_password',
                                            event.target.value,
                                        )
                                    }
                                    autoComplete="current-password"
                                />
                                <InputError
                                    message={form.errors.current_password}
                                />
                            </div>
                        </SettingsRow>
                    )}
                </SettingsCard>
            </form>

            <DeleteUser />

            <UnsavedBar
                open={form.isDirty}
                onReset={() => form.reset()}
                onSave={save}
                saving={form.processing}
            />
        </>
    );
}

Profile.layout = SettingsLayout;
