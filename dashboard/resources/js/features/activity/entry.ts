import {
    ArrowRightLeft,
    BellRing,
    Braces,
    Cable,
    CircleArrowUp,
    Clock,
    Copy,
    Cpu,
    DatabaseBackup,
    FolderPlus,
    FolderX,
    Gauge,
    Globe,
    HardDrive,
    HeartPulse,
    History,
    Layers,
    LifeBuoy,
    LockKeyhole,
    Moon,
    PackagePlus,
    Pencil,
    Power,
    RefreshCw,
    Rocket,
    RotateCw,
    Server,
    ShieldAlert,
    ShieldOff,
    Trash2,
    UserPlus,
    Undo2,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

type Entry = App.Data.Activity.ActivityEntryData;

/** The feed's filters, as the page gets them back. */
export type Filters = {
    project: string | null;
    person?: string | null;
    kind: string | null;
    state?: string | null;
    limit?: number;
};

const icons: Record<string, LucideIcon> = {
    deploy: Rocket,
    redeploy: RefreshCw,
    rollback: Undo2,
    update: CircleArrowUp,
    promotion: ArrowRightLeft,
    created: Copy,
    service: PackagePlus,
    copy: DatabaseBackup,
    project: FolderPlus,
    environment: Layers,
    variable: Braces,
    domain: Globe,
    server: Server,
    member: UserPlus,
    alert: BellRing,
    recovery: RotateCw,
};

/** Alerts and changes say what they're about (`topic`, TeamActivity). */
const topicIcons: Record<string, LucideIcon> = {
    deploy: Rocket,
    health: HeartPulse,
    traffic: Gauge,
    server: Server,
    resources: Cpu,
    disk: HardDrive,
    certificate: LockKeyhole,
    backup: DatabaseBackup,
    security: ShieldAlert,
    firewall: ShieldOff,
    cron: Clock,
    launchroom: LifeBuoy,
    update: CircleArrowUp,
    hibernation: Moon,
    closed: FolderX,
    recovery: RotateCw,
    removed: Trash2,
    edited: Pencil,
    connection: Cable,
    protection: LockKeyhole,
    power: Power,
};

export function entryIcon(entry: Entry): LucideIcon {
    return (
        (entry.topic ? topicIcons[entry.topic] : undefined) ??
        icons[entry.kind] ??
        History
    );
}

/** The feed filtered to the alerts still open, on the same page. */
export function openOnlyHref(url: string, filters: Filters): string {
    const query = new URLSearchParams({ kind: 'alerts', state: 'open' });

    // The project page's URL already names the project.
    if (filters.project && !url.includes(filters.project)) {
        query.set('project', filters.project);
    }

    return `${url}?${query}`;
}
