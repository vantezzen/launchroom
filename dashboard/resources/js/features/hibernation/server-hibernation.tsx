import { Link } from '@inertiajs/react';
import { ArrowRight, Moon } from 'lucide-react';
import { useState } from 'react';
import { SidePanel, SheetSection } from '@/components/patterns/sheet';
import { Button } from '@/components/ui/button';
import { plural } from '@/lib/format';
import { clockTime, memoryAmount, memoryText } from './hibernation';

/**
 * The server's memory freed by hibernation (docs/24 §13.5): one line in
 * "What runs here" ("Hibernation frees about 1.2 GB") with the services
 * in a sheet, and the service that could hibernate as one quiet line.
 */
export function ServerHibernationLine({
    hibernation,
}: {
    hibernation: App.Data.Hibernation.ServerHibernationData;
}) {
    const [open, setOpen] = useState(false);
    const count = hibernation.services.length;

    return (
        <div className="flex flex-col gap-2 border-b px-6 py-4">
            {count > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                    <span className="inline-flex items-center gap-2 type-body">
                        <Moon
                            aria-hidden="true"
                            className="size-3.5 text-status-idle"
                        />
                        Hibernation frees {memoryText(hibernation.freedMb)}
                    </span>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setOpen(true)}
                    >
                        {plural(count, 'service')}
                        <ArrowRight aria-hidden="true" />
                    </Button>
                </div>
            )}
            {hibernation.recommendation && hibernation.recommendationHref && (
                <p className="type-small text-muted-foreground">
                    {hibernation.recommendation}{' '}
                    <Link
                        href={hibernation.recommendationHref}
                        className="text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                    >
                        Turn on hibernation
                    </Link>
                </p>
            )}
            <SidePanel
                open={open}
                onOpenChange={setOpen}
                title="Hibernating here"
                description={`Their memory, ${memoryText(hibernation.freedMb)}, is free for other services. Each wakes on its next request.`}
            >
                <SheetSection>
                    <ul className="-mx-5 divide-y">
                        {hibernation.services.map((service) => (
                            <li key={service.href}>
                                <Link
                                    href={service.href}
                                    className="flex items-center gap-3 px-5 py-3 transition-colors duration-fast hover:bg-hover"
                                >
                                    <Moon
                                        aria-hidden="true"
                                        className="size-3.5 shrink-0 text-status-idle"
                                    />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="truncate type-label">
                                            {service.name}
                                        </span>
                                        <span className="truncate type-small text-muted-foreground">
                                            {service.project} /{' '}
                                            {service.environment}, since{' '}
                                            {clockTime(service.since)}
                                        </span>
                                    </span>
                                    <span className="shrink-0 type-small text-muted-foreground tabular-nums">
                                        {service.freedMb > 0
                                            ? memoryAmount(service.freedMb)
                                            : null}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </SheetSection>
            </SidePanel>
        </div>
    );
}
