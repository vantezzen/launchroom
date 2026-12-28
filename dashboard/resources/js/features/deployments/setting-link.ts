import { section, show } from '@/routes/projects/services';

type Target = { project: string; environment: string; service: string };

/** Fields whose page or row isn’t named after them. */
const DEPLOY_FIELDS: Record<
    string,
    { page: App.Enums.ServiceSettingsSection; focus: string }
> = {
    healthcheck: { page: 'deploy', focus: 'health-check' },
    drainSeconds: { page: 'deploy', focus: 'drain' },
    rolloutTimeoutSeconds: { page: 'deploy', focus: 'rollout-timeout' },
    healthTimeoutSeconds: { page: 'deploy', focus: 'health-timeout' },
    stopTimeoutSeconds: { page: 'deploy', focus: 'stop-timeout' },
    overlapOnVolumes: { page: 'deploy', focus: 'volume-overlap' },
    schedule: { page: 'schedule', focus: 'schedule' },
    entrypoint: { page: 'advanced', focus: 'entrypoint' },
    capabilities: { page: 'advanced', focus: 'capabilities' },
    files: { page: 'advanced', focus: 'config-files' },
    shmSizeMb: { page: 'advanced', focus: 'memory-and-user' },
    tmpfs: { page: 'advanced', focus: 'memory-and-user' },
    user: { page: 'advanced', focus: 'memory-and-user' },
};

const kebab = (field: string) =>
    field.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`);

/**
 * Which page of the service a changed item (`ChangeItem.path`) is on, and
 * the row to bring into view there (`?focus=`, focus-setting.ts).
 */
export function settingPlace(path: string): {
    page: App.Enums.ServiceSettingsSection;
    focus: string | null;
} {
    const [root, , group, field] = path.split('.');

    if (root !== 'services') {
        return { page: 'variables', focus: null };
    }

    switch (group) {
        case 'build':
            return {
                page: 'build',
                focus:
                    field === 'dockerfilePath'
                        ? 'dockerfile'
                        : field === 'target'
                          ? 'build-target'
                          : kebab(field ?? ''),
            };
        case 'deploy':
            return (
                DEPLOY_FIELDS[field ?? ''] ?? {
                    page: 'deploy',
                    focus: kebab(field ?? ''),
                }
            );
        case 'scaling':
            return {
                page: 'scaling',
                focus:
                    field === 'cpus' || field === 'memoryMb'
                        ? 'memory'
                        : field === 'replicas'
                          ? 'replicas'
                          : 'placement',
            };
        case 'source':
            return { page: 'source', focus: 'image' };
        case 'branchOverride':
            return { page: 'source', focus: 'branch' };
        case 'variables':
        case 'connectionVariables':
        case 'sharedVariables':
            return { page: 'variables', focus: null };
        default:
            return { page: 'general', focus: null };
    }
}

/** The link to the setting; variables have a panel tab of their own (D121). */
export function settingHref(target: Target, path: string): string {
    const { page, focus } = settingPlace(path);

    return page === 'variables'
        ? show({ ...target, tab: 'variables' }).url
        : section(
              { ...target, section: page },
              focus ? { query: { focus } } : undefined,
          ).url;
}
