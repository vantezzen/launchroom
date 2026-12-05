import { vocabulary } from '@/lib/vocabulary';
import type {
    DeviceKind,
    DeviceStatus,
} from '@/components/devices/device-image';
import { formatCores, formatMemory } from '@/lib/format';

/**
 * Sizes on server pages (design-system §3.3 "Numbers"): one decimal under
 * 10, none from 10, so the same disk reads "278 GB" on every surface.
 */
export function formatSize(mb: number | null | undefined): string {
    return formatMemory(mb);
}

/** "73 GB free of 278 GB" (the Usage tile, the host check, the disk). */
export function formatFreeOf(freeMb: number, totalMb: number): string {
    return `${formatSize(Math.max(0, freeMb))} free of ${formatSize(totalMb)}`;
}

/** "45 seconds", "1 minute", "3 hours", "26 days": how long a server has been offline, in words. */
export function offlineFor(
    lastSeenAt: string | null,
    now: number = Date.now(),
): string | null {
    if (lastSeenAt === null) {
        return null;
    }

    const seconds = Math.max(
        0,
        Math.round((now - new Date(lastSeenAt).getTime()) / 1000),
    );
    const units: [string, number][] = [
        ['day', 86_400],
        ['hour', 3_600],
        ['minute', 60],
        ['second', 1],
    ];

    for (const [unit, size] of units) {
        if (seconds >= size || unit === 'second') {
            const count = Math.floor(seconds / size);

            return `${count} ${unit}${count === 1 ? '' : 's'}`;
        }
    }

    return null;
}

/**
 * The likely next step for an offline server (U36): a short outage is
 * usually a reboot or a network blip ("What to check"); after a day the
 * machine is more likely gone ("Replace").
 */
export function offlineAction(
    lastSeenAt: string | null,
    now: number = Date.now(),
): 'check' | 'replace' {
    if (lastSeenAt === null) {
        return 'replace';
    }

    return now - new Date(lastSeenAt).getTime() >= 86_400_000
        ? 'replace'
        : 'check';
}

/** "used / total GB" with one unit ("5.1 / 8 GB"). */
export function formatUsedOf(usedMb: number, totalMb: number): string {
    const unitGb = totalMb >= 1024;
    const scale = (mb: number) => (unitGb ? mb / 1024 : mb);
    const digits = (value: number) =>
        value < 10 ? value.toFixed(1) : String(Math.round(value));

    return `${digits(scale(usedMb))} / ${digits(scale(totalMb))} ${unitGb ? 'GB' : 'MB'}`;
}

export type SpecPart = { key: 'cpu' | 'memory' | 'disk'; text: string };

/** "4.0 of 12 GB" (usage tiles: the value is the percentage, this the context). */
export function formatOf(usedMb: number, totalMb: number): string {
    return formatUsedOf(usedMb, totalMb).replace(' / ', ' of ');
}

/** ["12 cores", "11.7 GB memory", "366 GB disk"], labelled so no number stands alone. */
export function specItems(
    specs: App.Data.Servers.ServerSpecsData | null | undefined,
): SpecPart[] {
    if (!specs) {
        return [];
    }

    const out: SpecPart[] = [];

    if (specs.cpus !== null) {
        out.push({ key: 'cpu', text: formatCores(specs.cpus) });
    }

    if (specs.memoryMb !== null) {
        out.push({
            key: 'memory',
            text: `${formatMemory(specs.memoryMb)} memory`,
        });
    }

    if (specs.diskTotalMb !== null) {
        out.push({
            key: 'disk',
            text: `${formatMemory(specs.diskTotalMb)} disk`,
        });
    }

    return out;
}

/** The spec items as text (the enrolment card's fact line). */
export function specParts(
    specs: App.Data.Servers.ServerSpecsData | null | undefined,
): string[] {
    return specItems(specs).map((part) => part.text);
}

export function deviceStatus(status: App.Enums.ServerStatus): DeviceStatus {
    switch (status) {
        case 'online':
            return 'online';
        case 'unreachable':
            return 'unreachable';
        case 'pending_approval':
            return 'pending';
        default:
            return 'offline';
    }
}

export function deviceKind(server: {
    device?: App.Data.Servers.DeviceData | null;
}): DeviceKind {
    return server.device?.kind ?? 'unknown';
}

/** "Hetzner, Frankfurt", "Berlin", "Hetzner" or null. */
export function placeLabel(server: {
    device?: App.Data.Servers.DeviceData | null;
    location?: App.Data.Servers.LocationData | null;
}): string | null {
    const parts = [
        server.device?.providerName ?? null,
        server.location?.label ?? null,
    ].filter((part): part is string => part !== null && part !== '');

    return parts.length > 0 ? parts.join(', ') : null;
}

/** The problem servers first, then the dashboard's server, then by name. */
export function fleetOrder(
    a: App.Data.Servers.ServerData,
    b: App.Data.Servers.ServerData,
): number {
    const rank = (server: App.Data.Servers.ServerData) =>
        vocabulary.ServerStatus[server.status].isDown
            ? 0
            : server.status === 'pending_approval'
              ? 1
              : server.isControlPlane
                ? 2
                : 3;

    return rank(a) - rank(b) || a.name.localeCompare(b.name);
}

/**
 * A server's open alerts as its card and hero show them (docs/15 §3.6):
 * "offline" is left out because the status already says so.
 */
export function serverAlerts(
    alerts: App.Data.Alerts.OpenAlertData[],
): App.Data.Alerts.OpenAlertData[] {
    return alerts.filter((alert) => alert.rule !== 'server_offline');
}
