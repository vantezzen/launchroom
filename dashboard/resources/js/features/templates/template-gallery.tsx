import { Plus, Search, TriangleAlert, Users } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Logo } from '@/components/logo';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { plural } from '@/lib/format';
import { largerThanBiggest, memoryWords } from './fit';

type Template = App.Data.Templates.TemplateSummaryData;
type Room = App.Data.Templates.ServerRoomData;

/** A stable key: a team's template may share its id with another team's. */
export function templateKey(template: Template): string {
    return template.teamTemplate?.publicId ?? template.id;
}

/**
 * The catalog as an app grid (docs/17 §4): search, category pills and a
 * card per template (logo, name, one line, what it runs). `compact` is the
 * two-column version inside the canvas' add sheet. launchroom's templates
 * come first; the team's own follow under "Your templates" (D136), with
 * "Add your own template" for people who may add one.
 */
export function TemplateGallery({
    templates,
    categories,
    onOpen,
    compact = false,
    room,
    onAdd,
}: {
    templates: Template[];
    categories: Record<string, string>;
    onOpen: (template: Template) => void;
    compact?: boolean;
    /** The team's servers, for "More than your biggest server" (U27). */
    room?: Room | null;
    /** Opens "Add your own template"; absent for people who can't add one. */
    onAdd?: () => void;
}) {
    const [search, setSearch] = useState('');
    const [category, setCategory] = useState<string | null>(null);
    const used = Object.entries(categories).filter(([id]) =>
        templates.some((template) => template.category === id),
    );
    const hasTeam = templates.some(
        (template) => template.teamTemplate !== null,
    );
    const grid = cn(
        'grid gap-4',
        compact
            ? 'grid-cols-1 sm:grid-cols-2'
            : 'sm:grid-cols-2 lg:grid-cols-3',
    );
    const shown = useMemo(() => {
        const query = search.trim().toLowerCase();

        return templates.filter(
            (template) =>
                (category === null || template.category === category) &&
                (query === '' ||
                    `${template.name} ${template.tagline} ${categories[template.category] ?? ''}`
                        .toLowerCase()
                        .includes(query)),
        );
    }, [templates, categories, category, search]);
    const builtIn = shown.filter((template) => template.teamTemplate === null);
    const own = shown.filter((template) => template.teamTemplate !== null);

    return (
        <div className="flex flex-col gap-5">
            <div
                className={cn(
                    'flex flex-col gap-3',
                    !compact && 'sm:flex-row sm:items-center',
                )}
            >
                <div className={cn('relative', compact ? 'w-full' : 'sm:w-72')}>
                    <Search
                        aria-hidden="true"
                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    />
                    <Input
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search apps and stacks"
                        aria-label="Search templates"
                        className="pl-9"
                    />
                </div>
                <div
                    role="radiogroup"
                    aria-label="Category"
                    className="-mx-1 flex flex-wrap gap-1.5 px-1"
                >
                    {[[null, 'All'] as const, ...used].map(([id, label]) => (
                        <button
                            key={id ?? 'all'}
                            type="button"
                            role="radio"
                            aria-checked={category === id}
                            onClick={() => setCategory(id)}
                            className={cn(
                                'h-8 rounded-full border px-3 type-small transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                category === id
                                    ? 'border-foreground bg-foreground text-background'
                                    : 'bg-card text-muted-foreground hover:border-border-strong hover:text-foreground',
                            )}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            </div>

            {builtIn.length === 0 && (!hasTeam || own.length === 0) ? (
                <p className="rounded-xl border border-dashed p-8 text-center type-body text-muted-foreground">
                    Nothing matches “{search}”.
                </p>
            ) : (
                builtIn.length > 0 && (
                    <ul className={grid}>
                        {builtIn.map((template) => (
                            <li key={templateKey(template)}>
                                <TemplateCard
                                    template={template}
                                    category={categories[template.category]}
                                    onOpen={onOpen}
                                    compact={compact}
                                    tooBig={largerThanBiggest(
                                        template.preview,
                                        room,
                                    )}
                                />
                            </li>
                        ))}
                    </ul>
                )
            )}

            {hasTeam ? (
                <section
                    aria-labelledby="your-templates"
                    className={cn('flex flex-col gap-3', !compact && 'mt-4')}
                >
                    <h2 id="your-templates" className="type-heading">
                        Your templates
                    </h2>
                    <ul className={grid}>
                        {own.map((template) => (
                            <li key={templateKey(template)}>
                                <TemplateCard
                                    template={template}
                                    category={categories[template.category]}
                                    onOpen={onOpen}
                                    compact={compact}
                                    tooBig={largerThanBiggest(
                                        template.preview,
                                        room,
                                    )}
                                />
                            </li>
                        ))}
                        {onAdd && (
                            <li>
                                <AddTemplateTile
                                    onAdd={onAdd}
                                    compact={compact}
                                />
                            </li>
                        )}
                    </ul>
                </section>
            ) : (
                onAdd && <AddTemplateRow onAdd={onAdd} />
            )}
        </div>
    );
}

/**
 * The last tile of "Your templates": the same footprint as a card, dashed,
 * so it reads as a place for one more.
 */
function AddTemplateTile({
    onAdd,
    compact,
}: {
    onAdd: () => void;
    compact: boolean;
}) {
    return (
        <button
            type="button"
            onClick={onAdd}
            className={cn(
                'flex h-full min-h-32 w-full flex-col items-center justify-center gap-2 rounded-[14px] border border-dashed text-center text-muted-foreground transition-colors duration-fast hover:border-border-strong hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
                compact ? 'p-4' : 'p-5',
            )}
        >
            <Plus aria-hidden="true" className="size-5" />
            <span className="type-label">Add your own template</span>
        </button>
    );
}

/**
 * Before the team has a template of its own: one quiet row under the
 * catalog, so the way to add one is there without a section for nothing.
 */
function AddTemplateRow({ onAdd }: { onAdd: () => void }) {
    return (
        <button
            type="button"
            onClick={onAdd}
            className="group flex w-full items-center gap-3 rounded-[14px] border border-dashed px-4 py-3 text-left transition-colors duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
        >
            <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-recessed text-muted-foreground group-hover:text-foreground">
                <Plus aria-hidden="true" className="size-4" />
            </span>
            <span className="flex min-w-0 flex-col">
                <span className="type-label">Add your own template</span>
                <span className="type-small text-muted-foreground">
                    Upload a template file or paste its GitHub address. It shows
                    up here for your whole team.
                </span>
            </span>
        </button>
    );
}

function TemplateCard({
    template,
    category,
    onOpen,
    compact,
    tooBig,
}: {
    template: Template;
    category?: string;
    onOpen: (template: Template) => void;
    compact: boolean;
    tooBig: boolean;
}) {
    const broken = (template.teamTemplate?.problems.length ?? 0) > 0;
    const logos = compact
        ? []
        : [
              ...new Set(
                  template.preview.services.map((service) => service.logo),
              ),
          ].filter((logo) => logo !== template.logo);

    return (
        <button
            type="button"
            onClick={() => onOpen(template)}
            className={cn(
                'group flex h-full w-full flex-col gap-4 rounded-[14px] border bg-card text-left shadow-card transition-[border-color,box-shadow] duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
                compact ? 'p-4' : 'p-5',
            )}
        >
            <span className="flex items-start gap-3">
                <Logo
                    kind={template.logo}
                    name={template.name}
                    size={44}
                    decorative
                />
                <span className="flex min-w-0 flex-col gap-0.5 pt-0.5">
                    <span className="type-heading">{template.name}</span>
                    {template.teamTemplate ? (
                        <span className="flex items-center gap-1 type-small text-muted-foreground">
                            <Users aria-hidden="true" className="size-3" />
                            Added by your team
                        </span>
                    ) : (
                        category && (
                            <span className="type-small text-muted-foreground">
                                {category}
                            </span>
                        )
                    )}
                </span>
            </span>
            <span className="line-clamp-2 type-body text-muted-foreground">
                {template.tagline}
            </span>
            <span className="mt-auto flex items-center gap-2 border-t pt-3 type-small text-muted-foreground">
                <span className="flex -space-x-1.5" aria-hidden="true">
                    {logos.slice(0, 3).map((logo) => (
                        <Logo
                            key={logo}
                            kind={logo}
                            size={20}
                            decorative
                            className="ring-2 ring-card"
                        />
                    ))}
                </span>
                <span className="flex min-w-0 flex-col">
                    {broken ? (
                        <span className="flex items-center gap-1 text-foreground">
                            <TriangleAlert
                                aria-hidden="true"
                                className="size-3.5 shrink-0 text-status-progress"
                            />
                            <span className="sr-only">Warning: </span>
                            Doesn’t pass launchroom’s checks
                        </span>
                    ) : (
                        <span className="truncate">
                            {plural(
                                template.preview.services.length,
                                'service',
                            )}{' '}
                            using up to {memoryWords(template.preview.memoryMb)}
                        </span>
                    )}
                    {tooBig && (
                        <span className="flex items-center gap-1 text-foreground">
                            <TriangleAlert
                                aria-hidden="true"
                                className="size-3.5 shrink-0 text-status-progress"
                            />
                            <span className="sr-only">Warning: </span>
                            Needs more memory than your biggest server
                        </span>
                    )}
                </span>
            </span>
        </button>
    );
}
