import { CopyValue } from '@/components/copy-value';
import { SettingsBody } from '@/components/settings/settings-card';
import { SetUpEmail } from '@/features/email-settings/set-up-email';

/** Flashed once after inviting; launchroom stores only a hash of each link. */
export type InvitationLinks = {
    emailed: boolean;
    links: { email: string; url: string }[];
};

/**
 * The links of the invitations just made, shown this one time (D175):
 * the way in while email isn't set up, a second way otherwise.
 */
export function InvitationLinksPanel({
    invited,
    canSetUpEmail,
}: {
    invited: InvitationLinks;
    canSetUpEmail: boolean;
}) {
    const one = invited.links.length === 1;

    return (
        <SettingsBody className="flex animate-enter flex-col gap-3 bg-recessed py-4">
            <div className="flex flex-col gap-0.5">
                <p className="type-label">
                    {one ? 'Invitation link' : 'Invitation links'}
                </p>
                <p className="type-small text-muted-foreground">
                    {invited.emailed
                        ? `Also sent by email. ${one ? 'The link is' : 'The links are'} shown only once.`
                        : `Nothing was sent, because email isn’t set up. Send ${one ? 'the link' : 'each person their link'} yourself. ${one ? 'It is' : 'They are'} shown only once.`}{' '}
                    {!invited.emailed && (
                        <SetUpEmail canSetUp={canSetUpEmail} />
                    )}
                </p>
            </div>
            <ul className="flex flex-col gap-3">
                {invited.links.map((link) => (
                    <li key={link.email} className="flex flex-col gap-1">
                        <span className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                            For {link.email}
                        </span>
                        <CopyValue
                            value={link.url}
                            label={`invitation link for ${link.email}`}
                            className="bg-card"
                        />
                    </li>
                ))}
            </ul>
        </SettingsBody>
    );
}
