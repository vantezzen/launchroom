import { Head } from '@inertiajs/react';
import { Page, PageHeader } from '@/components/patterns/page';
import { ActivityFeed } from '@/features/activity/activity-feed';
import { activity } from '@/routes/projects';
import ProjectLayout from '@/features/app-shell/project-layout';

type Props = App.Data.Canvas.ProjectShellPropsData & {
    entries: App.Data.Activity.ActivityEntryData[];
    hasMore: boolean;
    openAlerts: App.Data.Activity.ActivityOpenAlertsData;
    filters: {
        project: string | null;
        kind: string | null;
        state?: string | null;
        limit?: number;
    };
};

/**
 * Project activity: the team feed filtered to this project (deploys,
 * rollbacks, promotions, environment copies, services added).
 */
export default function ProjectActivity({
    project,
    entries,
    hasMore,
    openAlerts,
    filters,
}: Props) {
    return (
        <>
            <Head title={`Activity - ${project.name}`} />
            <Page>
                <PageHeader
                    title="Activity"
                    description={`What happened in ${project.name}, newest first.`}
                />
                <ActivityFeed
                    entries={entries}
                    hasMore={hasMore}
                    openAlerts={openAlerts}
                    url={activity(project.id).url}
                    filters={filters}
                    teamKinds={false}
                />
            </Page>
        </>
    );
}

ProjectActivity.layout = ProjectLayout;
