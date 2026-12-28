import { useQuery } from '@tanstack/react-query';
import { Undo2 } from 'lucide-react';
import { serviceDeploymentsQuery } from './service-deployments';

/**
 * One line where saved settings are shown while a rollback is live (D176):
 * the version that runs has the settings from back then (docs/04 §8).
 */
export function RolledBackNote({ services }: { services: string[] }) {
    if (services.length === 0) {
        return null;
    }

    return (
        <p
            role="note"
            className="flex max-w-[65ch] items-start gap-2 type-small text-muted-foreground"
        >
            <Undo2 aria-hidden="true" className="mt-0.5 size-3.5 shrink-0" />
            <span>
                {services.length === 1
                    ? `${services[0]} runs an older version with its settings from then.`
                    : `${services.slice(0, -1).join(', ')} and ${services.at(-1)} run older versions with their settings from then.`}{' '}
                The next deploy uses the settings shown here.
            </span>
        </p>
    );
}

/** The note for one service, from its deployments. */
export function ServiceRolledBackNote({
    project,
    environment,
    service,
}: {
    project: string;
    environment: string;
    service: string;
}) {
    const { data } = useQuery(
        serviceDeploymentsQuery(project, environment, service),
    );
    const live = data?.deployments.find((deployment) => deployment.isActive);

    return (
        <RolledBackNote
            services={live?.trigger === 'rollback' ? [live.serviceName] : []}
        />
    );
}
