import {
    Activity,
    ArrowRightLeft,
    BookOpen,
    ChartColumnStacked,
    FolderKanban,
    HardDrive,
    ListChecks,
    Plug,
    ScrollText,
    Server,
    Settings,
    ShieldAlert,
    ShieldCheck,
} from 'lucide-react';
import { mcpServer } from '@/routes';
import { index as activity } from '@/routes/activity';
import { index as analytics } from '@/routes/analytics';
import { index as teamLogs } from '@/routes/logs';
import { show as onboarding } from '@/routes/onboarding';
import { index as projects } from '@/routes/projects';
import { index as security } from '@/routes/security';
import { index as servers } from '@/routes/servers';
import { index as storage } from '@/routes/storage';
import { index as settingsHome } from '@/routes/settings';
import type { NavMainItem } from './nav-main';

/**
 * Where an item sits in the sidebar (docs/08 §1, D114): `start` under
 * Search, `main` the pages people use every day, `bottom` the quiet group
 * pinned above the account row.
 */
export type NavPlacement = 'start' | 'main' | 'bottom';

export type TeamNavItem = NavMainItem & {
    /** Extra words ⌘K matches on. */
    keywords: string;
    /** The `g` shortcut, shown in ⌘K. */
    shortcut?: string;
    /** On phones, this item's count shows on More while it sits there (open alerts, U41). */
    countOnMore?: boolean;
    placement: NavPlacement;
    /** Never one of the phone bar's links; it sits in More. */
    notInBar?: boolean;
};

type Signals = Pick<
    App.Data.Inertia.SharedPropsData,
    | 'onboardingProgress'
    | 'updateAvailable'
    | 'teams'
    | 'securityActionNeeded'
    | 'openAlertCount'
    | 'docsUrl'
> &
    Partial<
        Pick<App.Data.Inertia.SharedPropsData, 'import' | 'storageAttention'>
    >;

/** A badge number that stays readable: 1–99, then "99+". */
export function badge(count: number): string | undefined {
    if (count <= 0) {
        return undefined;
    }

    return count > 99 ? '99+' : String(count);
}

/**
 * The team pages, in sidebar order (docs/08 §1, D114). The sidebar, the
 * phone bar with its More sheet and ⌘K's Navigate group are all built from
 * this list, so they can't drift. The main group follows daily use:
 * Projects (home, where deploys happen), Servers, Storage, Logs (the first stop
 * when something breaks), Analytics, Security (its count is what pulls
 * people in). Activity, MCP, Docs and Settings are reached less often and sit
 * at the bottom; Backups is a Settings page.
 */
export function teamNavItems(signals: Signals): TeamNavItem[] {
    const progress = signals.onboardingProgress;
    const items: (TeamNavItem | false)[] = [
        // The first-run checklist stays reachable until every step is
        // done, or the owner removed it once only skipped steps were left
        // (docs/08 §3, D109).
        Boolean(
            progress &&
            !progress.complete &&
            !(progress.settled && progress.dismissed),
        ) && {
            title: 'Get started',
            href: onboarding(),
            icon: ListChecks,
            meta: progress ? `${progress.done}/${progress.total}` : undefined,
            keywords: 'onboarding checklist setup first steps',
            placement: 'start',
        },
        // A running import is a place to come back to (D134): its count
        // while it runs, a dot while it waits on an answer.
        Boolean(signals.import) && {
            title: signals.import?.label ?? 'Import',
            href: signals.import?.href ?? '',
            icon: ArrowRightLeft,
            meta:
                signals.import?.status === 'needs_you'
                    ? undefined
                    : `${signals.import?.projectsReady ?? 0}/${signals.import?.projectsTotal ?? 0}`,
            dot:
                signals.import?.status === 'needs_you'
                    ? 'Needs input'
                    : undefined,
            keywords: 'import migrate progress',
            placement: 'start',
        },
        {
            title: 'Projects',
            href: projects(),
            icon: FolderKanban,
            keywords: 'apps home',
            shortcut: 'g p',
            placement: 'main',
        },
        {
            title: 'Servers',
            href: servers(),
            icon: Server,
            keywords: 'machines hosts fleet',
            shortcut: 'g s',
            placement: 'main',
        },
        {
            title: 'Storage',
            href: storage(),
            icon: HardDrive,
            // Storage that is missing, mixed up or on two servers (D170).
            meta: badge(signals.storageAttention ?? 0),
            signal: (signals.storageAttention ?? 0) > 0,
            keywords: 'disks drives network nfs volumes space speed',
            placement: 'main',
            notInBar: true,
        },
        // Owners and admins (docs/08 §12).
        signals.teams?.canSearchLogs === true && {
            title: 'Logs',
            href: teamLogs(),
            icon: ScrollText,
            keywords: 'search logs all projects',
            placement: 'main',
        },
        {
            title: 'Analytics',
            href: analytics(),
            icon: ChartColumnStacked,
            keywords: 'traffic requests visitors',
            placement: 'main',
        },
        {
            title: 'Security',
            href: security(),
            icon: signals.securityActionNeeded ? ShieldAlert : ShieldCheck,
            // Things to fix: packages that need action (docs/22 §9.1).
            meta: badge(signals.securityActionNeeded),
            signal: signals.securityActionNeeded > 0,
            keywords: 'vulnerabilities findings firewall waf cve',
            placement: 'main',
        },
        {
            title: 'Activity',
            href: activity(),
            icon: Activity,
            // Open alerts; the number is the non-colour cue.
            meta: badge(signals.openAlertCount),
            signal: signals.openAlertCount > 0,
            countOnMore: true,
            keywords: 'alerts feed events history what happened',
            placement: 'bottom',
        },
        {
            title: 'MCP',
            href: mcpServer(),
            icon: Plug,
            keywords:
                'ai agent app assistant claude cursor codex vs code gemini connect',
            placement: 'bottom',
        },
        {
            title: 'Docs',
            href: signals.docsUrl,
            icon: BookOpen,
            external: true,
            keywords: 'documentation help guides',
            placement: 'bottom',
        },
        {
            title: 'Settings',
            href: settingsHome(),
            icon: Settings,
            // Settings pages live under /settings/*; any of them is "here".
            activePrefix: '/settings',
            dot: signals.updateAvailable ? 'Update ready' : undefined,
            keywords:
                'team account preferences backups storage restore members',
            placement: 'bottom',
        },
    ];

    return items.filter((item): item is TeamNavItem => item !== false);
}

/** The items of one sidebar group, in order. */
export function navGroup(
    items: TeamNavItem[],
    placement: NavPlacement,
): TeamNavItem[] {
    return items.filter((item) => item.placement === placement);
}

/** How many places the phone bar links to; Search and More follow. */
const PHONE_BAR_LINKS = 3;

/**
 * Phones (D114): the bar holds the first three main pages (Projects,
 * Servers, then Logs or, without it, Analytics); the More sheet lists the
 * rest in sidebar order, Get started first.
 */
export function phoneNav(items: TeamNavItem[]): {
    bar: TeamNavItem[];
    more: TeamNavItem[];
    /** The open-alert count More shows (D114 keeps Activity in More, U41). */
    moreCount: string | undefined;
} {
    const bar = navGroup(items, 'main')
        .filter((item) => !item.notInBar)
        .slice(0, PHONE_BAR_LINKS);
    const more = items.filter((item) => !bar.includes(item));

    return {
        bar,
        more,
        moreCount: more.find((item) => item.countOnMore && item.meta)?.meta,
    };
}
