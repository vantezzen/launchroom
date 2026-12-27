import {
    ArchiveRestore,
    Boxes,
    Paintbrush,
    CalendarClock,
    Container,
    Database,
    GitBranch,
    HardDrive,
    Layers,
    Link2,
    Moon,
    Network,
    Plug,
    Rocket,
    ShieldCheck,
    SlidersHorizontal,
    TriangleAlert,
    Wrench,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type {
    SettingsNavGroup,
    SettingsNavPage,
} from '@/components/settings/types';
import { hasBackups } from './backups-section';
import type { SettingsContext } from './settings-context';

export type SectionId = App.Enums.ServiceSettingsSection;

type SectionPage = SettingsNavPage<SectionId>;

/**
 * A group of pages in the sidebar (`SettingsShell`): General at the top and
 * Advanced and Danger zone at the bottom need no title.
 */
export type SettingsArea = SettingsNavGroup<SectionId>;

/**
 * The Settings tab's structure for one service (docs/08 §16): which pages
 * exist depends on the kind. Backups sit beside Volumes (its data).
 * Variables are a panel tab of their own (D121), not a page here.
 */
export function settingsAreas(context: SettingsContext): SettingsArea[] {
    const { node, settings, canUpdate, canDelete } = context;
    const kind = node.kind;
    const { web, listens } = node.capabilities;
    const sourceIcon =
        settings.source.type === 'database'
            ? Database
            : settings.source.type === 'bucket'
              ? HardDrive
              : settings.source.type === 'image'
                ? Container
                : GitBranch;
    const page = (
        id: SectionId,
        label: string,
        icon: LucideIcon,
        when = true,
    ): SectionPage[] => (when ? [{ id, label, icon }] : []);

    // An external service runs elsewhere (D159): its name, where it is and
    // how to remove it.
    if (kind === 'external') {
        return [
            {
                id: 'general',
                label: null,
                pages: [
                    ...page('general', 'General', SlidersHorizontal),
                    ...page('source', 'Connection', Plug),
                ],
            },
            {
                id: 'more',
                label: null,
                pages: page(
                    'danger',
                    'Danger zone',
                    TriangleAlert,
                    canUpdate || canDelete,
                ),
            },
        ];
    }

    const areas: SettingsArea[] = [
        {
            id: 'general',
            label: null,
            pages: page('general', 'General', SlidersHorizontal),
        },
        {
            id: 'build',
            label: 'Build & deploy',
            pages: [
                ...page('source', 'Source', sourceIcon),
                ...page('build', 'Build', Boxes, kind === 'app'),
                ...page(
                    'deploy',
                    'Deploy',
                    Rocket,
                    kind !== 'database' && kind !== 'bucket',
                ),
                ...page('schedule', 'Schedule', CalendarClock, kind === 'cron'),
            ],
        },
        {
            id: 'network',
            label: 'Network',
            pages: [
                ...page('domains', 'Domains', Link2, web),
                ...page('networking', 'Private network', Network, listens),
                ...page('firewall', 'Web firewall', ShieldCheck, web),
            ],
        },
        {
            id: 'resources',
            label: 'Resources',
            pages: [
                ...page('scaling', 'Scaling', Layers),
                ...page('hibernation', 'Hibernation', Moon, web),
                ...page(
                    'volumes',
                    'Volumes',
                    HardDrive,
                    settings.volumes.length > 0 || (canUpdate && web),
                ),
                ...page('backups', 'Backups', ArchiveRestore, hasBackups(node)),
                ...page(
                    'maintenance',
                    'Maintenance',
                    Paintbrush,
                    hasMaintenance(context),
                ),
            ],
        },
        {
            id: 'more',
            label: null,
            pages: [
                ...page('advanced', 'Advanced', Wrench),
                ...page(
                    'danger',
                    'Danger zone',
                    TriangleAlert,
                    canUpdate || canDelete,
                ),
            ],
        },
    ];

    return areas.filter((area) => area.pages.length > 0);
}

/** Managed Postgres, for people who may query its data (D169). */
function hasMaintenance({ settings, canQueryData }: SettingsContext): boolean {
    return (
        canQueryData === true &&
        settings.source.type === 'database' &&
        settings.source.engine === 'postgres'
    );
}

/** The page shown for `/settings` without a section (wide layout). */
export const DEFAULT_SECTION: SectionId = 'general';
