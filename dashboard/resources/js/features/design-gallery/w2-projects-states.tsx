import type { ReactNode } from 'react';
import { NoServerNotice } from '@/features/new-project/no-server-notice';
import { TeamWelcomeCard } from '@/features/projects/team-welcome-card';

/**
 * Projects home (U26, U06) with sample data: "This team has no server yet"
 * for someone who may add one, for a member who asks an owner, and with a
 * server waiting for approval; the one-time welcome for a new member.
 */
export const title = 'Projects: no server and welcome';

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <span className="type-small text-muted-foreground">{label}</span>
            {children}
        </div>
    );
}

export default function W2ProjectsStates() {
    return (
        <div className="flex flex-col gap-8">
            <State label="No server, team owner">
                <NoServerNotice
                    readiness={{
                        hasServer: false,
                        waitingForApproval: 0,
                        canAddServer: true,
                    }}
                />
            </State>
            <State label="No server, developer">
                <NoServerNotice
                    readiness={{
                        hasServer: false,
                        waitingForApproval: 0,
                        canAddServer: false,
                    }}
                />
            </State>
            <State label="A server waiting for approval">
                <NoServerNotice
                    readiness={{
                        hasServer: false,
                        waitingForApproval: 1,
                        canAddServer: true,
                    }}
                />
            </State>
            <State label="Welcome, a developer who just joined">
                <TeamWelcomeCard
                    welcome={{
                        teamName: 'Dev’s team',
                        line: 'Mara Lindqvist added you as a developer. You deploy and edit projects.',
                        canCreateProject: true,
                        projectName: 'shop',
                        projectHref: '#',
                    }}
                />
            </State>
            <State label="Welcome, a viewer in a team without projects">
                <TeamWelcomeCard
                    welcome={{
                        teamName: 'Dev’s team',
                        line: 'Mara Lindqvist added you as a viewer. You can see everything without changing it.',
                        canCreateProject: false,
                        projectName: null,
                        projectHref: null,
                    }}
                />
            </State>
        </div>
    );
}
