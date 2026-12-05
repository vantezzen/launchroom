import { Link, router } from '@inertiajs/react';
import { ChevronRight, FolderOpen, Plus, Search, X } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { openCommandPalette } from '@/features/command-palette/command-palette';
import { modShortcut } from '@/lib/platform';
import { importMethod } from '@/routes/projects';
import { dismiss } from '@/routes/projects/welcome';

type Welcome = App.Data.Projects.TeamWelcomeData;

type Start = {
    key: string;
    icon: LucideIcon;
    title: string;
    line: string;
    href?: string;
    onClick?: () => void;
};

/** Up to three starting points the member's role allows, most useful first. */
export function welcomeStarts(welcome: Welcome): Start[] {
    return [
        ...(welcome.projectName && welcome.projectHref
            ? [
                  {
                      key: 'project',
                      icon: FolderOpen,
                      title: `Open ${welcome.projectName}`,
                      line: 'See its services, deploys and logs on the canvas.',
                      href: welcome.projectHref,
                  },
              ]
            : []),
        ...(welcome.canCreateProject
            ? [
                  {
                      key: 'new',
                      icon: Plus,
                      title: 'Deploy something new',
                      line: 'Paste a repository, an image or pick a template.',
                      href: importMethod().url,
                  },
              ]
            : []),
        {
            key: 'search',
            icon: Search,
            title: `Find anything with ${modShortcut('K')}`,
            line: 'Projects, services, deployments and settings in one search.',
            onClick: () => openCommandPalette(),
        },
    ].slice(0, 3);
}

/**
 * The one-time "Welcome to <team>" card on Projects (U26): who added you
 * and what your role lets you do, then two or three places to start.
 * Dismissing it is stored on the membership; it also goes after two weeks.
 */
export function TeamWelcomeCard({ welcome }: { welcome: Welcome }) {
    const row =
        'group flex w-full items-center gap-4 px-5 py-3.5 text-left transition-colors duration-fast hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none focus-visible:ring-inset';
    const close = () =>
        router.delete(dismiss().url, {
            preserveScroll: true,
            only: ['welcome'],
        });

    return (
        <section
            aria-labelledby="team-welcome"
            className="overflow-hidden rounded-[14px] border bg-card shadow-card"
        >
            <div className="flex items-start gap-4 px-5 pt-5 pb-4">
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <h2 id="team-welcome" className="type-heading">
                        Welcome to {welcome.teamName}
                    </h2>
                    <p className="type-body text-muted-foreground">
                        {welcome.line}
                    </p>
                </div>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Dismiss the welcome"
                    title="Dismiss"
                    onClick={close}
                    className="-mt-1 -mr-2 shrink-0 text-muted-foreground"
                >
                    <X aria-hidden="true" />
                </Button>
            </div>
            <ul className="divide-y border-t">
                {welcomeStarts(welcome).map((item) => {
                    const Icon = item.icon;
                    const content = (
                        <>
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-lg border bg-recessed">
                                <Icon
                                    aria-hidden="true"
                                    className="size-4 text-muted-foreground"
                                />
                            </span>
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="truncate type-label text-foreground">
                                    {item.title}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    {item.line}
                                </span>
                            </span>
                            <ChevronRight
                                aria-hidden="true"
                                className="size-4 shrink-0 text-muted-foreground transition-colors duration-fast group-hover:text-foreground"
                            />
                        </>
                    );

                    return (
                        <li key={item.key}>
                            {item.href ? (
                                <Link href={item.href} className={row}>
                                    {content}
                                </Link>
                            ) : (
                                <button
                                    type="button"
                                    onClick={item.onClick}
                                    className={row}
                                >
                                    {content}
                                </button>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
