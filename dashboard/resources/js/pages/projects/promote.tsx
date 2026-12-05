import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeftRight, ArrowRight } from 'lucide-react';
import { EmptyState } from '@/components/patterns/empty-state';
import { MetaLine } from '@/components/patterns/meta-line';
import { Page, PageHeader } from '@/components/patterns/page';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
} from '@/components/ui/select';
import ProjectLayout from '@/features/app-shell/project-layout';
import { Comparison } from '@/features/staged-changes/promote-comparison';
import { headerDescription } from '@/features/staged-changes/promote-words';
import { settings } from '@/routes/projects';
import { show } from '@/routes/promotions';

type ComparisonData = App.Data.Promotions.PromotionComparisonData;

type Props = App.Data.Canvas.ProjectShellPropsData & {
    comparison: ComparisonData | null;
    cards: {
        from: App.Data.Promotions.PromotionEnvironmentCardData;
        to: App.Data.Promotions.PromotionEnvironmentCardData;
    } | null;
    canDeploy: boolean;
};

function EnvironmentCard({
    card,
    role,
    environments,
    exclude,
    onChange,
}: {
    card: App.Data.Promotions.PromotionEnvironmentCardData;
    role: 'From' | 'To';
    environments: App.Data.Promotions.PromotionEnvironmentData[];
    exclude: string;
    onChange: (id: string) => void;
}) {
    return (
        <div className="flex min-w-0 flex-1 flex-col gap-3 rounded-[14px] border bg-card p-4 shadow-card">
            <div className="flex items-center justify-between gap-3">
                <span className="type-small text-muted-foreground">{role}</span>
                <Select value={card.id} onValueChange={onChange}>
                    <SelectTrigger
                        size="sm"
                        className="h-7 w-auto gap-1.5 border-none px-2 shadow-none"
                        aria-label={`${role} environment`}
                    >
                        <span className="type-small text-muted-foreground">
                            Change
                        </span>
                    </SelectTrigger>
                    <SelectContent align="end">
                        {environments
                            .filter((environment) => environment.id !== exclude)
                            .map((environment) => (
                                <SelectItem
                                    key={environment.id}
                                    value={environment.id}
                                >
                                    {environment.name}
                                </SelectItem>
                            ))}
                    </SelectContent>
                </Select>
            </div>
            <div className="flex flex-col gap-1">
                <span className="truncate type-heading">{card.name}</span>
                <span className="type-small text-muted-foreground">
                    {card.revision !== null ? (
                        <MetaLine>
                            <span className="type-mono-small">
                                #{card.revision}
                            </span>
                            {card.deployedAt && (
                                <span>
                                    Deployed <TimeAgo value={card.deployedAt} />
                                </span>
                            )}
                        </MetaLine>
                    ) : (
                        'Not deployed yet'
                    )}
                </span>
            </div>
            <span className="type-small text-muted-foreground tabular-nums">
                {card.live} of {card.services}{' '}
                {card.services === 1 ? 'service' : 'services'} live
            </span>
        </div>
    );
}

/**
 * Compare & promote (flows §12, direction §9.10): the two environments as
 * cards with the direction between them (swap on click), the changes per
 * service with distinct + / ~ / − gutters, secrets inline, and
 * **Promote and deploy** (stage and deploy in one step) with "Stage only"
 * as the secondary.
 */
export default function PromotePage({
    project,
    comparison,
    cards,
    canDeploy,
}: Props) {
    const navigate = (from: string, to: string) =>
        router.visit(show(project.id, { query: { from, to } }).url, {
            preserveState: false,
        });

    return (
        <>
            <Head title={`Compare & promote - ${project.name}`} />
            <Page>
                <PageHeader
                    title="Compare & promote"
                    description={
                        comparison
                            ? headerDescription(
                                  comparison.items,
                                  comparison.images.length,
                                  comparison.from.name,
                                  comparison.to.name,
                              )
                            : 'Move configuration between environments without redoing it by hand.'
                    }
                />

                {comparison && cards && (
                    <div className="flex flex-col items-stretch gap-3 sm:flex-row sm:items-center">
                        <EnvironmentCard
                            card={cards.from}
                            role="From"
                            environments={comparison.environments}
                            exclude={comparison.to.id}
                            onChange={(id) => navigate(id, comparison.to.id)}
                        />
                        <Button
                            variant="outline"
                            size="icon"
                            className="self-center rounded-full"
                            aria-label={`Swap: promote ${comparison.to.name} to ${comparison.from.name}`}
                            title="Swap direction"
                            onClick={() =>
                                navigate(comparison.to.id, comparison.from.id)
                            }
                        >
                            <ArrowRight
                                aria-hidden="true"
                                className="max-sm:rotate-90"
                            />
                        </Button>
                        <EnvironmentCard
                            card={cards.to}
                            role="To"
                            environments={comparison.environments}
                            exclude={comparison.from.id}
                            onChange={(id) => navigate(comparison.from.id, id)}
                        />
                    </div>
                )}

                {comparison ? (
                    <Comparison
                        key={`${comparison.from.id}-${comparison.to.id}`}
                        project={project}
                        comparison={comparison}
                        canDeploy={canDeploy}
                    />
                ) : (
                    <EmptyState
                        icon={ArrowLeftRight}
                        action={
                            <Button variant="outline" asChild>
                                <Link
                                    href={
                                        settings({
                                            project: project.id,
                                            section: 'environments',
                                        }).url
                                    }
                                >
                                    Manage environments
                                </Link>
                            </Button>
                        }
                    >
                        This project has one environment. Create another, like
                        staging, to promote between them.
                    </EmptyState>
                )}
            </Page>
        </>
    );
}

PromotePage.layout = ProjectLayout;
