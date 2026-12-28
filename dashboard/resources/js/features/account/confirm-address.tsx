import { useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/address-proof';

/**
 * How an account made through a copied invitation link confirms its
 * address: a new password through a mailed link, or through one printed on
 * the server while this launchroom can't send email.
 */
export function ConfirmAddress({
    email,
    mailConfigured,
}: {
    email: string;
    mailConfigured: boolean;
}) {
    const form = useForm<{ email?: string }>({});

    if (!mailConfigured) {
        return (
            <span className="flex flex-col gap-1">
                <span>
                    Email isn’t set up here. Ask someone with access to the
                    server to run this and send you the link it prints:
                </span>
                <code className="type-mono [overflow-wrap:anywhere]">
                    sudo ./launchroom reset-password {email}
                </code>
            </span>
        );
    }

    return (
        <span className="flex flex-col items-start gap-2">
            <span>
                We send you a link to choose a new password. You’re signed out
                on every device, and passkeys, two-factor sign-in, tokens and
                connected apps are removed.
            </span>
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={form.processing}
                onClick={() => form.post(store().url)}
            >
                {form.processing && <Spinner />}
                Send link and sign out
            </Button>
            <InputError message={form.errors.email} />
        </span>
    );
}
