import type { ReactNode } from 'react';
import { AttentionSummary } from '@/components/patterns/attention-summary';
import type { AttentionItem } from '@/components/patterns/attention-summary';
import { LearnMore } from '@/components/patterns/learn-more';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { Button } from '@/components/ui/button';

const problems: AttentionItem[] = [
    {
        id: 'web',
        tone: 'error',
        title: 'web in acme-store failed to deploy',
        detail: 'Build failed: pnpm lockfile is out of date. Still serving 3b7d5e1.',
        action: (
            <Button size="sm" variant="outline">
                See why
            </Button>
        ),
    },
    {
        id: 'postgres',
        tone: 'warning',
        title: 'postgres in listmonk has no backup yet',
        detail: 'Add a backup destination to protect its data.',
        href: '#',
    },
    {
        id: 'server-3',
        tone: 'warning',
        title: 'server-3 is offline',
        detail: 'Offline for 26 days. 2 replicas were placed here.',
        href: '#',
    },
    {
        id: 'certificate',
        tone: 'info',
        title: 'shop.acme.com is waiting for DNS',
        detail: 'Usually a few minutes, can take up to a day.',
        href: '#',
    },
    {
        id: 'updates',
        tone: 'info',
        title: 'Umami has a new release',
        detail: '2.13 is out; you run 2.11.',
        href: '#',
    },
];

function Example({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

/**
 * Shared primitives from the UX sweep (D119): attention first as rows, the
 * reason beside a disabled action and the one docs link.
 */
export default function ShellStates() {
    return (
        <div className="flex flex-col gap-8">
            <div className="grid gap-6 lg:grid-cols-2">
                <Example label="AttentionSummary: 68 items, the rest in Activity">
                    <AttentionSummary
                        title="Needs attention"
                        items={problems.slice(0, 3)}
                        total={68}
                        more={{ href: '#', label: '65 more in Activity' }}
                    />
                </Example>
                <Example label="AttentionSummary: 5 items, Show all in place">
                    <AttentionSummary
                        title="Backups need attention"
                        summary="11 of 16 backed up in the last day"
                        items={problems}
                    />
                </Example>
                <Example label="AttentionSummary: one item">
                    <AttentionSummary
                        title="Needs attention"
                        items={problems.slice(1, 2)}
                    />
                </Example>
                <Example label="AttentionSummary: nothing (renders nothing)">
                    <div className="rounded-xl border border-dashed px-4 py-6 text-center type-small text-faint">
                        <AttentionSummary title="Needs attention" items={[]} />
                        Nothing needs attention.
                    </div>
                </Example>
            </div>

            <div className="grid gap-6 lg:grid-cols-2">
                <Example label="ReasonHint: blocked, with the way out">
                    <ReasonHint
                        reason="This team has no server yet."
                        fix={{ label: 'Add a server', href: '#' }}
                    >
                        <Button disabled>Create and deploy</Button>
                    </ReasonHint>
                </Example>
                <Example label="ReasonHint: right-aligned footer">
                    <ReasonHint
                        align="end"
                        reason="Fix the broken reference in web first."
                        fix={{ label: 'Show it', href: '#' }}
                    >
                        <Button disabled>Apply</Button>
                    </ReasonHint>
                </Example>
                <Example label="ReasonHint: ready (no reason)">
                    <ReasonHint reason={null}>
                        <Button>Create and deploy</Button>
                    </ReasonHint>
                </Example>
                <Example label="LearnMore">
                    <p className="type-small text-muted-foreground">
                        The update stops the old copy first, a few seconds
                        offline.{' '}
                        <LearnMore page="troubleshooting/builds#memory" />
                    </p>
                    <p className="type-small text-muted-foreground">
                        Without webhooks, launchroom checks every minute.{' '}
                        <LearnMore page="builds/git-providers">
                            How pushes arrive
                        </LearnMore>
                    </p>
                </Example>
            </div>
        </div>
    );
}
