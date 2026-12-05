import { Box, Globe, Server } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { TraceFindForm, TraceFindResult } from './trace-find';
import { TracePasteForm } from './trace-paste';

const GHOST: { key: string; icon: LucideIcon; label: string }[] = [
    { key: 'visitor', icon: Globe, label: 'Visitor' },
    { key: 'edge', icon: Server, label: 'Edge server' },
    { key: 'app', icon: Server, label: 'App server' },
    { key: 'service', icon: Box, label: 'Service' },
];

/** The path a trace will draw, as a quiet outline above the paste field. */
function GhostPath() {
    return (
        <div aria-hidden="true" className="relative grid grid-cols-4 px-2 py-6">
            <span className="absolute inset-x-[12.5%] top-[calc(1.5rem+20px)] border-t-[1.5px] border-dashed border-border-strong" />
            {GHOST.map(({ key, icon: Icon, label }) => (
                <span
                    key={key}
                    className="relative flex flex-col items-center gap-2 text-center"
                >
                    <span className="flex size-10 items-center justify-center rounded-xl border border-dashed border-border-strong bg-recessed text-faint">
                        <Icon className="size-4" />
                    </span>
                    <span className="type-small text-muted-foreground">
                        {label}
                    </span>
                </span>
            ))}
        </div>
    );
}

/**
 * The trace page without a trace (docs/23 §6): the paste field, with the
 * server's answer when the last paste couldn't be read, then "Find a
 * recent request" for someone who has an address and a time but no ray
 * (a visitor's complaint), with its answer under it.
 */
export function TraceEmpty({
    error,
    input,
    find,
    findInput,
}: {
    error?: string | null;
    input?: string | null;
    /** The answer to a search; null when the address couldn't be read, absent without a search. */
    find?: App.Data.Traces.TraceFindData | null;
    findInput?: { url: string; at: string | null };
}) {
    return (
        <Page size="narrow">
            <PageHeader
                title="Paste a ray"
                description="See where a request went: which servers it passed, what the firewall decided and how your app answered."
            />
            <div className="flex flex-col gap-3">
                <div className="flex flex-col overflow-hidden rounded-xl border bg-card shadow-card">
                    <div className="border-b bg-recessed">
                        <GhostPath />
                    </div>
                    <div className="p-5">
                        <TracePasteForm
                            key={`${input ?? ''}|${error ?? ''}`}
                            initial={input ?? ''}
                            error={error}
                            autoFocus
                        />
                    </div>
                </div>
                <p className="type-small text-muted-foreground">
                    A response without an X-Launchroom-Ray header didn’t pass
                    through launchroom.
                </p>
            </div>
            <Section
                id="find"
                title="Find a recent request"
                description="Without a ray, start from the address and roughly when it happened."
                className="scroll-mt-20"
            >
                <div className="flex flex-col gap-4">
                    <div className="rounded-xl border bg-card p-5 shadow-card">
                        <TraceFindForm
                            key={`${findInput?.url ?? ''}|${findInput?.at ?? ''}`}
                            initialUrl={findInput?.url ?? ''}
                            initialAt={findInput?.at ?? null}
                        />
                    </div>
                    {findInput && find !== undefined && (
                        <TraceFindResult find={find} input={findInput.url} />
                    )}
                </div>
            </Section>
        </Page>
    );
}
