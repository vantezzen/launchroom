import { Link, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { cn } from '@/lib/utils';
import { create } from '@/routes/imports';
import { SourceLogo } from './source-picker';

/** Who may import: owners and admins (`projects.import`). */
export function useCanImport(): boolean {
    return usePage().props.teams?.canImport ?? false;
}

/**
 * The quiet way in from New project, the empty projects page and Get
 * started (proposal §7.1): the three platforms' marks, one line, an arrow.
 * Renders nothing for people who may not import.
 */
export function ImportEntryRow({ className }: { className?: string }) {
    const allowed = useCanImport();

    if (!allowed) {
        return null;
    }

    return (
        <Link
            href={create().url}
            className={cn(
                'group inline-flex max-w-full items-center gap-3 rounded-lg px-1 py-1 type-label text-muted-foreground transition-colors duration-fast hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                className,
            )}
        >
            <span
                aria-hidden="true"
                className="flex shrink-0 items-center -space-x-1.5"
            >
                <SourceLogo kind="dokploy" size={20} />
                <SourceLogo kind="coolify" size={20} className="relative" />
                <SourceLogo kind="railway" size={20} className="relative" />
                <SourceLogo kind="heroku" size={20} className="relative" />
                <SourceLogo kind="vercel" size={20} className="relative" />
            </span>
            <span className="min-w-0">
                Import your projects from another platform
            </span>
            <ArrowRight
                aria-hidden="true"
                className="size-3.5 shrink-0 transition-transform duration-fast group-hover:translate-x-0.5"
            />
        </Link>
    );
}
