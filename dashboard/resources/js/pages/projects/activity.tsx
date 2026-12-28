import { Head } from '@inertiajs/react';
import { Page, PageHeader } from '@/components/patterns/page';
import { ActivityFeed } from '@/features/activity/activity-feed';
import { activity } from '@/routes/projects';
import ProjectLayout from '@/features/app-shell/project-layout';

type Props = App.Data.Canvas.ProjectShellPropsData & {
    people: App.Data.Activity.ActivityPersonData[];
    entries: App.Data.Activity.ActivityEntryData[];
    hasMore: boolean;
    openAlerts: App.Data.Activity.ActivityOpenAlertsData;
    filters: {
        project: string | null;
        person: string | null;
        kind: string | null;
        state?: string | null;
        limit?: number;
    };
};

/**
 * Project activity: the team feed filtered to this project (deploys,
 * rollbacks, promotions and changes).
 */
export default function ProjectActivity({
    project,
    people,
    entries,
    hasMore,
    openAlerts,
    filters,
}: Props) {
    return (
        <>
            <Head title={`Activity - ${project.name}`} />
            <Page>
                <PageHeader title="Activity" />
                <ActivityFeed
                    people={people}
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
