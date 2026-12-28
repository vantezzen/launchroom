import { vocabulary } from '@/lib/vocabulary';
import { Head, router, useForm } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { MetaLine } from '@/components/patterns/meta-line';
import { SidePanel, SheetSection } from '@/components/patterns/sheet';
import { TimeAgo } from '@/components/time-ago';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { initials } from '@/lib/format';
import { consoleRecording as consoleRecordingRoute } from '@/routes/team';
import {
    destroy as destroyInvitation,
    store as storeInvitation,
} from '@/routes/team/invitations';
import {
    destroy as destroyMember,
    permissions as updatePermissions,
    update as updateMember,
} from '@/routes/team/members';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import SettingsLayout from '@/features/settings/settings-layout';
import { InvitationLinksPanel } from '@/features/team/invitation-links';
import type { InvitationLinks } from '@/features/team/invitation-links';
import { RoleChip, SignInFacts } from '@/features/team/member-facts';
import { useFlash } from '@/hooks/use-flash';

type Props = {
    team: App.Data.Teams.TeamData;
    members: App.Data.Teams.MemberData[];
    invitations: App.Data.Teams.InvitationData[];
    canManageMembers: boolean;
    /** Whether invitations go out by email (Settings → Email). */
    mailConfigured: boolean;
    canSetUpEmail: boolean;
    assignableRoles: App.Enums.TeamRole[];
    /** Opt-in console transcripts (docs/03 §11.5). */
    consoleRecording?: { enabled: boolean; canChange: boolean };
};

/** Access a developer can be given on top of the role (docs/09 R9, R33). */
const accessLabel: Partial<Record<App.Enums.Permission, string>> = {
    'containers.exec': 'Console',
    'databases.query': 'Data',
    'secrets.reveal_non_production': 'Secrets outside production',
};

function setGrant(
    member: App.Data.Teams.MemberData,
    permission: App.Enums.Permission,
    on: boolean,
) {
    const next = on
        ? [...new Set([...member.grants, permission])]
        : member.grants.filter((grant) => grant !== permission);

    router.put(
        updatePermissions(member.id).url,
        { permissions: next },
        { preserveScroll: true },
    );
}

function AccessChips({ member }: { member: App.Data.Teams.MemberData }) {
    const labels = member.grants
        // The chip shares its row with the name; the menu has the full label.
        .map((grant) =>
            grant === 'secrets.reveal_non_production'
                ? 'Secrets'
                : accessLabel[grant],
        )
        .filter((label): label is string => Boolean(label));

    if (!roles[member.role].takesGrants || labels.length === 0) {
        return null;
    }

    return (
        <span className="hidden type-small text-muted-foreground sm:inline">
            + {labels.join(', ')}
        </span>
    );
}

const roles = vocabulary.TeamRole;

const roleLabel = (role: App.Enums.TeamRole): string => roles[role].label;

/** Least access first, so the safe choice is on top (Owner last). */
const ROLE_ORDER: App.Enums.TeamRole[] = [
    'viewer',
    'developer',
    'admin',
    'owner',
];

function ordered(assignable: App.Enums.TeamRole[]): App.Enums.TeamRole[] {
    return ROLE_ORDER.filter((role) => assignable.includes(role));
}

function defaultRole(assignable: App.Enums.TeamRole[]): App.Enums.TeamRole {
    return assignable.includes('developer')
        ? 'developer'
        : ordered(assignable)[0];
}

function MemberAvatar({ name }: { name: string }) {
    return (
        <Avatar className="size-9">
            <AvatarFallback className="bg-hover type-label text-muted-foreground">
                {initials(name)}
            </AvatarFallback>
        </Avatar>
    );
}

/**
 * The `⋯` menu of a member: role (when it can change) and remove/leave,
 * confirmed in a popover anchored to the menu button (design-system §6:
 * no destructive buttons in lists).
 */
function MemberMenu({
    member,
    teamName,
    assignableRoles,
}: {
    member: App.Data.Teams.MemberData;
    teamName: string;
    assignableRoles: App.Enums.TeamRole[];
}) {
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const leaving = member.isCurrentUser;

    const grantable = member.grantable.filter(
        (permission) => accessLabel[permission],
    );

    if (!member.canEdit && !member.canRemove && grantable.length === 0) {
        return <span className="w-8" aria-hidden="true" />;
    }

    const remove = () => {
        setBusy(true);
        router.delete(destroyMember(member.id).url, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setConfirming(false);
            },
        });
    };

    return (
        <Popover open={confirming} onOpenChange={setConfirming}>
            <DropdownMenu modal={false}>
                <PopoverAnchor asChild>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Options for ${member.name}`}
                        >
                            <MoreHorizontal aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                </PopoverAnchor>
                <DropdownMenuContent align="end" className="w-56">
                    {member.canEdit && (
                        <>
                            <DropdownMenuLabel className="type-small text-muted-foreground">
                                Role
                            </DropdownMenuLabel>
                            <DropdownMenuRadioGroup
                                value={member.role}
                                onValueChange={(role) =>
                                    router.patch(
                                        updateMember(member.id).url,
                                        { role },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {assignableRoles.map((role) => (
                                    <DropdownMenuRadioItem
                                        key={role}
                                        value={role}
                                    >
                                        {roleLabel(role)}
                                    </DropdownMenuRadioItem>
                                ))}
                            </DropdownMenuRadioGroup>
                        </>
                    )}
                    {grantable.length > 0 && (
                        <>
                            {member.canEdit && <DropdownMenuSeparator />}
                            <DropdownMenuLabel className="type-small text-muted-foreground">
                                Access
                            </DropdownMenuLabel>
                            {grantable.map((permission) => (
                                <DropdownMenuCheckboxItem
                                    key={permission}
                                    checked={member.grants.includes(permission)}
                                    onCheckedChange={(on) =>
                                        setGrant(
                                            member,
                                            permission,
                                            on === true,
                                        )
                                    }
                                >
                                    {accessLabel[permission]}
                                </DropdownMenuCheckboxItem>
                            ))}
                        </>
                    )}
                    {(member.canEdit || grantable.length > 0) &&
                        member.canRemove && <DropdownMenuSeparator />}
                    {member.canRemove && (
                        <DropdownMenuItem
                            className="text-status-error focus:text-status-error"
                            onSelect={() => setConfirming(true)}
                        >
                            {leaving ? 'Leave team…' : 'Remove from team…'}
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
            <PopoverContent align="end" className="flex w-80 flex-col gap-3">
                <div className="flex flex-col gap-1">
                    <p className="type-label">
                        {leaving
                            ? `Leave ${teamName}?`
                            : `Remove ${member.name}?`}
                    </p>
                    <p className="type-body text-muted-foreground">
                        {leaving
                            ? 'You lose access to this team’s servers and projects.'
                            : `${member.name} loses access to this team’s servers and projects.`}
                    </p>
                </div>
                <div className="flex justify-end gap-2">
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setConfirming(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        size="sm"
                        variant="destructive"
                        disabled={busy}
                        onClick={remove}
                    >
                        {leaving ? 'Leave team' : 'Remove member'}
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}

function InvitePanel({
    open,
    onOpenChange,
    mailConfigured,
    assignableRoles,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mailConfigured: boolean;
    assignableRoles: App.Enums.TeamRole[];
}) {
    const form = useForm<{ emails: string; role: App.Enums.TeamRole }>({
        emails: '',
        role: defaultRole(assignableRoles),
    });
    const count = form.data.emails
        .split(/[\s,;]+/)
        .filter((part) => part.includes('@')).length;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeInvitation().url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('emails');
                onOpenChange(false);
            },
        });
    };

    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            title="Invite several people"
            description={
                mailConfigured
                    ? 'They get an email with a link that works once, for 7 days.'
                    : 'You get a link for each person that works once, for 7 days.'
            }
            size="sm"
            footer={
                <div className="flex justify-end gap-2">
                    <Button
                        variant="ghost"
                        type="button"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="invite-form"
                        disabled={form.processing || count === 0}
                    >
                        {form.processing && <Spinner />}
                        {mailConfigured ? 'Send' : 'Create'}
                        {count > 1 ? ` ${count} invitations` : ' invitation'}
                    </Button>
                </div>
            }
        >
            <form id="invite-form" onSubmit={submit} className="contents">
                <SheetSection>
                    <div className="grid gap-2">
                        <Label htmlFor="invite-emails">Email addresses</Label>
                        <Textarea
                            id="invite-emails"
                            value={form.data.emails}
                            onChange={(event) =>
                                form.setData('emails', event.target.value)
                            }
                            rows={4}
                            autoComplete="off"
                            spellCheck={false}
                            placeholder="mara@acme.com, jonas@acme.com"
                            autoFocus
                        />
                        <p className="type-small text-muted-foreground">
                            Separate several with commas or new lines.
                        </p>
                        <InputError message={form.errors.emails} />
                    </div>
                </SheetSection>
                <SheetSection title="Role">
                    <ChoiceTiles
                        label="Role"
                        columns={2}
                        value={form.data.role}
                        onChange={(role) => form.setData('role', role)}
                        options={ordered(assignableRoles).map((role) => ({
                            value: role,
                            label: roleLabel(role),
                            description: roles[role].summary,
                        }))}
                    />
                    <InputError message={form.errors.role} />
                </SheetSection>
            </form>
        </SidePanel>
    );
}

/**
 * The one-line invite at the top of the members card: address, role
 * (Developer by default) and Send invite, or Create invite while email
 * isn't set up. Several at once go through the sheet.
 */
function InlineInvite({
    mailConfigured,
    assignableRoles,
    onInviteSeveral,
}: {
    mailConfigured: boolean;
    assignableRoles: App.Enums.TeamRole[];
    onInviteSeveral: () => void;
}) {
    const form = useForm<{ email: string; role: App.Enums.TeamRole }>({
        email: '',
        role: defaultRole(assignableRoles),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeInvitation().url, {
            preserveScroll: true,
            onSuccess: () => form.reset('email'),
        });
    };

    return (
        <SettingsBody className="py-4">
            <form onSubmit={submit} className="flex flex-col gap-2">
                <Label htmlFor="invite-email" className="sr-only">
                    Email address
                </Label>
                <div className="flex flex-col gap-2 sm:flex-row">
                    <Input
                        id="invite-email"
                        type="email"
                        value={form.data.email}
                        onChange={(event) =>
                            form.setData('email', event.target.value)
                        }
                        placeholder="Email address"
                        autoComplete="off"
                        spellCheck={false}
                        className="sm:flex-1"
                    />
                    <Select
                        value={form.data.role}
                        onValueChange={(role) =>
                            form.setData('role', role as App.Enums.TeamRole)
                        }
                    >
                        <SelectTrigger
                            aria-label="Role"
                            className="w-full sm:w-36"
                        >
                            <SelectValue>
                                {roleLabel(form.data.role)}
                            </SelectValue>
                        </SelectTrigger>
                        <SelectContent
                            align="end"
                            avoidCollisions
                            collisionPadding={16}
                            className="max-w-[calc(100vw-2rem)]"
                        >
                            {ordered(assignableRoles).map((role) => (
                                <SelectItem
                                    key={role}
                                    value={role}
                                    textValue={roleLabel(role)}
                                >
                                    <span className="flex flex-col">
                                        <span>{roleLabel(role)}</span>
                                        <span className="type-small text-muted-foreground">
                                            {roles[role].summary}
                                        </span>
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button
                        type="submit"
                        disabled={
                            form.processing || !form.data.email.includes('@')
                        }
                    >
                        {form.processing && <Spinner />}
                        {mailConfigured ? 'Send invite' : 'Create invite'}
                    </Button>
                </div>
                <InputError message={form.errors.email ?? form.errors.role} />
                <button
                    type="button"
                    onClick={onInviteSeveral}
                    className="self-start type-small text-muted-foreground underline decoration-border-strong underline-offset-4 hover:text-foreground"
                >
                    Invite several people at once
                </button>
            </form>
        </SettingsBody>
    );
}

function InvitationRow({
    invitation,
    mailConfigured,
}: {
    mailConfigured: boolean;
    invitation: App.Data.Teams.InvitationData;
}) {
    const resend = () =>
        router.post(
            storeInvitation().url,
            { email: invitation.email, role: invitation.role },
            { preserveScroll: true },
        );
    const revoke = () =>
        router.delete(destroyInvitation(invitation.id).url, {
            preserveScroll: true,
        });

    return (
        <SettingsRow
            media={<MemberAvatar name={invitation.email} />}
            inline
            label={
                <span className="inline-flex flex-wrap items-center gap-2">
                    {invitation.email}
                    <span className="inline-flex h-5 items-center rounded-full border border-dashed px-2 type-small font-normal text-muted-foreground">
                        {invitation.expired ? 'Invite expired' : 'Invited'}
                    </span>
                </span>
            }
            description={
                invitation.expired ? (
                    mailConfigured ? (
                        'Send it again for a new link.'
                    ) : (
                        'Create a new link to invite them again.'
                    )
                ) : (
                    <MetaLine>
                        <span>
                            Expires <TimeAgo value={invitation.expiresAt} />
                        </span>
                        {invitation.invitedBy !== null &&
                            `Invited by ${invitation.invitedBy}`}
                    </MetaLine>
                )
            }
            className="py-3.5"
        >
            <RoleChip role={invitation.role} />
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label={`Options for the invitation to ${invitation.email}`}
                    >
                        <MoreHorizontal aria-hidden="true" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onSelect={resend}>
                        {mailConfigured ? 'Send again' : 'Create new link'}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={revoke}>
                        Revoke invitation
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </SettingsRow>
    );
}

/**
 * Settings → Members (docs/design/flows.md §16): one invite line on top,
 * people and pending invitations as rows with their role, changes behind
 * `⋯`, several invitations at once in a sheet. New invitation links show
 * once under the invite line.
 */
export default function TeamSettings({
    team,
    members,
    invitations,
    canManageMembers,
    mailConfigured,
    canSetUpEmail,
    assignableRoles,
    consoleRecording,
}: Props) {
    const flashed = useFlash<InvitationLinks>('invitationLinks');
    // A revoked or accepted invitation takes its link off the page.
    const links = (flashed?.links ?? []).filter((link) =>
        invitations.some((invitation) => invitation.email === link.email),
    );
    const [inviting, setInviting] = useState(false);
    const count = members.length;
    const pending = canManageMembers ? invitations.length : 0;

    return (
        <>
            <Head title="Members" />

            <SettingsCard
                title={team.name}
                description={
                    pending > 0
                        ? `${count} ${count === 1 ? 'member' : 'members'}, ${pending} invited`
                        : `${count} ${count === 1 ? 'member' : 'members'}`
                }
            >
                {canManageMembers && (
                    <InlineInvite
                        mailConfigured={mailConfigured}
                        assignableRoles={assignableRoles}
                        onInviteSeveral={() => setInviting(true)}
                    />
                )}
                {canManageMembers && flashed && links.length > 0 && (
                    <InvitationLinksPanel
                        invited={{ ...flashed, links }}
                        canSetUpEmail={canSetUpEmail}
                    />
                )}
                {members.map((member) => (
                    <SettingsRow
                        key={member.id}
                        media={<MemberAvatar name={member.name} />}
                        label={
                            <span className="inline-flex items-center gap-2">
                                {member.name}
                                {member.isCurrentUser && (
                                    <span className="type-small font-normal text-muted-foreground">
                                        You
                                    </span>
                                )}
                            </span>
                        }
                        description={
                            <MetaLine>
                                <span className="truncate">{member.email}</span>
                                <SignInFacts member={member} />
                            </MetaLine>
                        }
                        className="py-3.5"
                        inline
                    >
                        <AccessChips member={member} />
                        <RoleChip role={member.role} />
                        <MemberMenu
                            member={member}
                            teamName={team.name}
                            assignableRoles={assignableRoles}
                        />
                    </SettingsRow>
                ))}
                {canManageMembers &&
                    invitations.map((invitation) => (
                        <InvitationRow
                            key={invitation.id}
                            invitation={invitation}
                            mailConfigured={mailConfigured}
                        />
                    ))}
            </SettingsCard>

            {consoleRecording &&
                (consoleRecording.canChange || consoleRecording.enabled) && (
                    <SettingsCard
                        title="Console recording"
                        setting="console-recording"
                        description="Saves a transcript of what each console session showed."
                        footer="Recordings contain output but no keystrokes, with secret values masked. Reading one requires Console access and is recorded in the audit log."
                    >
                        <SettingsRow
                            label="Record console sessions"
                            description="Applies to sessions opened from now on."
                            htmlFor="record-console"
                            inline
                        >
                            <Switch
                                id="record-console"
                                checked={consoleRecording.enabled}
                                disabled={!consoleRecording.canChange}
                                onCheckedChange={(enabled) =>
                                    router.put(
                                        consoleRecordingRoute().url,
                                        { enabled },
                                        { preserveScroll: true },
                                    )
                                }
                            />
                        </SettingsRow>
                    </SettingsCard>
                )}

            {canManageMembers && (
                <InvitePanel
                    open={inviting}
                    onOpenChange={setInviting}
                    mailConfigured={mailConfigured}
                    assignableRoles={assignableRoles}
                />
            )}
        </>
    );
}

TeamSettings.layout = SettingsLayout;
