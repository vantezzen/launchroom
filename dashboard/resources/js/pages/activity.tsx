import { Head } from '@inertiajs/react';
import { Page, PageHeader } from '@/components/patterns/page';
import { ActivityFeed } from '@/features/activity/activity-feed';
import { AuditVerificationLine } from '@/features/security/audit-verification-line';
import { index } from '@/routes/activity';

type Props = {
    projects: App.Data.Canvas.ProjectLinkData[];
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
    auditVerification: App.Data.Security.AuditVerificationData | null;
};

/**
 * Team activity (sidebar, direction §5.4): the alerts still firing first,
 * then deploys, rollbacks, promotions and changes across the team's
 * projects, grouped by day, filterable by kind, project and person.
 */
export default function TeamActivity({
    projects,
    people,
    entries,
    hasMore,
    openAlerts,
    filters,
    auditVerification,
}: Props) {
    return (
        <>
            <Head title="Activity" />
            <Page>
                <PageHeader
                    title="Activity"
                    description="Deploys, promotions and changes across your projects."
                    actions={
                        <AuditVerificationLine
                            verification={auditVerification}
                        />
                    }
                />
                <ActivityFeed
                    people={people}
                    entries={entries}
                    hasMore={hasMore}
                    openAlerts={openAlerts}
                    url={index().url}
                    filters={filters}
                    projects={projects}
                />
            </Page>
        </>
    );
}

TeamActivity.layout = {
    breadcrumbs: [{ title: 'Activity', href: index() }],
};
