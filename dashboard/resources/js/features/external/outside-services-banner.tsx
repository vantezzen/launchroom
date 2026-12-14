import { router } from '@inertiajs/react';
import { ArrowRight, Cable } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { Button } from '@/components/ui/button';
import externalSuggestions from '@/routes/projects/external-suggestions';

type Suggestion = App.Data.External.ExternalSuggestionData;

function movesLine(suggestion: Suggestion): string {
    const moves = `Moves the values of ${suggestion.environments.join(', ')}.`;

    return suggestion.incomplete.length > 0
        ? `${moves} ${suggestion.incomplete.join(', ')} keeps its variables: a value is missing there.`
        : moves;
}

function countLabel(count: number): string {
    return count === 1 ? '1 outside service' : `${count} outside services`;
}

/**
 * Above the canvas (D162): outside services found in the apps' variables,
 * like a Stripe key or a Sentry DSN. Calm, one line; the review sheet
 * lists each one with the services and variables that name it, and puts
 * it on the canvas: an external service node the apps connect to, their
 * variables becoming references to it (staged, applied with the rest).
 * The page never receives a value.
 */
export function OutsideServicesBanner({
    project,
    environment,
    suggestions,
}: {
    project: string;
    environment: string;
    /** Deferred: undefined while it loads. */
    suggestions: Suggestion[] | undefined;
}) {
    const [open, setOpen] = useState(false);

    if (!suggestions || suggestions.length === 0) {
        return null;
    }

    const names = suggestions.map((suggestion) => suggestion.label);

    return (
        <>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 border-b px-3 py-2 md:px-4">
                <Cable
                    aria-hidden="true"
                    className="size-3.5 text-muted-foreground"
                />
                <span className="type-label">
                    Found {countLabel(suggestions.length)} in your variables
                </span>
                <span className="min-w-0 truncate type-small text-muted-foreground">
                    {names.join(', ')}
                </span>
                <Button
                    variant="ghost"
                    size="sm"
                    className="ml-auto"
                    onClick={() => setOpen(true)}
                >
                    Review <ArrowRight />
                </Button>
            </div>
            <OutsideServicesSheet
                open={open}
                onOpenChange={setOpen}
                project={project}
                environment={environment}
                suggestions={suggestions}
            />
        </>
    );
}

function OutsideServicesSheet({
    open,
    onOpenChange,
    project,
    environment,
    suggestions,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    project: string;
    environment: string;
    suggestions: Suggestion[];
}) {
    const [busy, setBusy] = useState<string | null>(null);
    const route = { project, environment };

    const post = (url: string, id: string, closeAfter: boolean) => {
        setBusy(id);
        router.post(
            url,
            { suggestion: id },
            {
                preserveScroll: true,
                onFinish: () => setBusy(null),
                onSuccess: () => {
                    if (closeAfter && suggestions.length <= 1) {
                        onOpenChange(false);
                    }
                },
            },
        );
    };

    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            size="lg"
            title="Outside services in your variables"
            description="Each becomes a node on the canvas that holds its values per environment. Your apps keep the same variable names, now pointing at it. Nothing is sent anywhere."
        >
            {suggestions.map((suggestion) => (
                <SheetSection
                    key={suggestion.id}
                    title={
                        <span className="inline-flex items-center gap-3">
                            <Logo
                                kind={suggestion.logo}
                                name={suggestion.label}
                                size={32}
                                decorative
                            />
                            <span className="flex flex-col">
                                <span className="type-label">
                                    {suggestion.label}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    {suggestion.category}
                                </span>
                            </span>
                        </span>
                    }
                >
                    <ul className="grid gap-2">
                        {suggestion.services.map((service) => (
                            <li
                                key={service.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <Logo
                                    kind={service.logo}
                                    name={service.name}
                                    size={20}
                                    decorative
                                />
                                <span className="type-label">
                                    {service.name}
                                </span>
                                {service.keys.map((key) => (
                                    <code
                                        key={key}
                                        className="rounded-md border bg-muted/40 px-1.5 py-0.5 type-mono-small"
                                    >
                                        {key}
                                    </code>
                                ))}
                            </li>
                        ))}
                    </ul>
                    <p className="mt-3 type-small text-muted-foreground">
                        {movesLine(suggestion)}
                    </p>
                    <div className="mt-3 flex flex-wrap justify-end gap-2">
                        <Button
                            variant="ghost"
                            size="sm"
                            disabled={busy !== null}
                            onClick={() =>
                                post(
                                    externalSuggestions.dismiss(route).url,
                                    suggestion.id,
                                    true,
                                )
                            }
                        >
                            Not now
                        </Button>
                        <Button
                            size="sm"
                            disabled={busy !== null}
                            onClick={() =>
                                post(
                                    externalSuggestions.move(route).url,
                                    suggestion.id,
                                    true,
                                )
                            }
                        >
                            Put on the canvas
                        </Button>
                    </div>
                </SheetSection>
            ))}
        </SidePanel>
    );
}
