import { ShieldCheck, ShieldOff } from 'lucide-react';
import { TimeAgo } from '@/components/time-ago';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { vocabulary } from '@/lib/vocabulary';

const roles = vocabulary.TeamRole;

/** The role as a chip; hover or focus says what it allows. */
export function RoleChip({ role }: { role: App.Enums.TeamRole }) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <span
                    tabIndex={0}
                    className="inline-flex h-6 cursor-default items-center rounded-full bg-hover px-2.5 type-small text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    {roles[role].label}
                </span>
            </TooltipTrigger>
            <TooltipContent className="max-w-64">
                {roles[role].summary}
            </TooltipContent>
        </Tooltip>
    );
}

/**
 * Owners and admins see how each person signs in: two-factor on or not
 * (an icon and the words), and when they last signed in.
 */
export function SignInFacts({ member }: { member: App.Data.Teams.MemberData }) {
    if (member.twoFactor === null) {
        return null;
    }

    return (
        <>
            <span className="inline-flex items-center gap-1">
                {member.twoFactor ? (
                    <ShieldCheck aria-hidden="true" className="size-3.5" />
                ) : (
                    <ShieldOff
                        aria-hidden="true"
                        className="size-3.5 text-status-progress"
                    />
                )}
                {member.twoFactor ? 'Two-factor on' : 'No two-factor'}
            </span>
            <span>
                {member.lastSignedInAt !== null ? (
                    <>
                        Signed in <TimeAgo value={member.lastSignedInAt} />
                    </>
                ) : (
                    'No sign-in recorded yet'
                )}
            </span>
        </>
    );
}
