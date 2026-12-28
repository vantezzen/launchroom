import { GitBranch, GitPullRequest } from 'lucide-react';
import { Section } from '@/components/patterns/section';
import { Button } from '@/components/ui/button';
import { listNames } from '@/lib/format';
import { ROWS } from './check-layout';
import { GitHubMark } from './start-field';
import { RowIcon, SwitchRow } from './switch-row';

/** What happens with new commits and pull requests (docs/08 §13.3). */
export function PushesSection({
    branch,
    connected,
    deployOnPush,
    previews,
    databases,
    connectUrl,
    onChange,
}: {
    branch: string;
    /** Through a git connection, which reports pushes and pull requests. */
    connected: boolean;
    deployOnPush: boolean;
    previews: boolean;
    /** Names of the databases a preview gets empty copies of. */
    databases: string[];
    /** A page that connects GitHub, for people who may. */
    connectUrl: string | null;
    onChange: (change: { deployOnPush?: boolean; previews?: boolean }) => void;
}) {
    const code = (
        <code className="rounded-[5px] bg-hover px-1.5 py-px type-mono-small">
            {branch}
        </code>
    );

    return (
        <Section title="Pushes">
            <div className={ROWS}>
                <SwitchRow
                    media={
                        <RowIcon>
                            <GitBranch />
                        </RowIcon>
                    }
                    title={
                        <>
                            {connected
                                ? 'Deploy every push to '
                                : 'Deploy new commits on '}
                            {code}
                        </>
                    }
                    line={connected ? undefined : 'Checked every minute'}
                    checked={deployOnPush}
                    onChange={(checked) => onChange({ deployOnPush: checked })}
                />
                <SwitchRow
                    media={
                        <RowIcon>
                            <GitPullRequest />
                        </RowIcon>
                    }
                    title="Create a preview for every pull request"
                    line={
                        connected
                            ? `Own address${databases.length > 0 ? `, empty ${listNames(databases)}` : ''}. Sleeps after 30 minutes without visitors.`
                            : 'Needs a GitHub connection'
                    }
                    checked={connected && previews}
                    disabled={!connected}
                    onChange={(checked) => onChange({ previews: checked })}
                    action={
                        !connected && connectUrl !== null ? (
                            // A new tab, so what was typed here stays.
                            <Button variant="outline" size="sm" asChild>
                                <a
                                    href={connectUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    <GitHubMark />
                                    Connect GitHub
                                    <span className="sr-only">
                                        (opens a new tab)
                                    </span>
                                </a>
                            </Button>
                        ) : undefined
                    }
                />
            </div>
        </Section>
    );
}
