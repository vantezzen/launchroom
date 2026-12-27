type Metrics = App.Data.Metrics.ServerMetricsData;
type Workload = App.Data.Servers.ServerWorkloadData;

export type Resource = 'cpu' | 'memory';

/** One line of "Services": a service, or a part of launchroom. */
export type UsageRow = {
    key: string;
    kind: 'service' | 'launchroom';
    name: string;
    /** The project and environment, or what the part does. */
    detail: string;
    /** Where a service opens. */
    target: {
        project: string;
        environment: string;
        service: string;
    } | null;
    /** The service's project; empty for launchroom's parts. */
    projectName: string;
    colorSlot: number | null;
    replicas: number;
    rollingOut: boolean;
    draining: boolean;
    limitMb: number | null;
    /** Measured now; null before the first sample. */
    cpuCores: number | null;
    memMb: number | null;
};

/** What a resource adds up to: the rows, other customers' CPU, and the rest. */
export type Accounting = {
    /** Used on the server now; null without a sample. */
    used: number | null;
    /** What the server has; null when unknown. */
    total: number | null;
    /** CPU the provider gave to other customers (part of `used`); 0 for memory. */
    steal: number;
    /** `used` minus everything named; never negative (samples are seconds apart). */
    rest: number;
};

export function amount(row: UsageRow, resource: Resource): number | null {
    return resource === 'cpu' ? row.cpuCores : row.memMb;
}

/** Services on this server and launchroom's own parts. */
export function usageRows(
    workloads: Workload[],
    metrics: Metrics | undefined,
): UsageRow[] {
    const rows = new Map<string, UsageRow>();

    for (const usage of metrics?.services ?? []) {
        if (usage.currentCpuCores === null && usage.currentMemMb === null) {
            continue;
        }

        const key = `${usage.environmentId}:${usage.serviceId}`;
        rows.set(key, {
            key,
            kind: 'service',
            name: usage.serviceName,
            detail: `${usage.projectName} / ${usage.environmentName}`,
            target: {
                project: usage.projectId,
                environment: usage.environmentId,
                service: usage.serviceId,
            },
            projectName: usage.projectName,
            colorSlot: usage.colorSlot,
            replicas: 0,
            rollingOut: false,
            draining: false,
            limitMb: null,
            cpuCores: usage.currentCpuCores,
            memMb: usage.currentMemMb,
        });
    }

    for (const workload of workloads) {
        const key = `${workload.environmentId}:${workload.serviceId}`;
        const row: UsageRow = rows.get(key) ?? {
            key,
            kind: 'service',
            name: workload.serviceName,
            detail: `${workload.projectName} / ${workload.environmentName}`,
            target: {
                project: workload.projectId,
                environment: workload.environmentId,
                service: workload.serviceId,
            },
            projectName: workload.projectName,
            colorSlot: null,
            replicas: 0,
            rollingOut: false,
            draining: false,
            limitMb: null,
            cpuCores: null,
            memMb: null,
        };

        row.replicas += 1;
        row.limitMb = (row.limitMb ?? 0) + workload.memoryMb;
        row.rollingOut ||= !workload.active && workload.role === 'serving';
        row.draining ||= workload.role === 'draining';
        rows.set(key, row);
    }

    const current = metrics?.current ?? null;
    const parts: Pick<
        App.Data.Metrics.SystemComponentUsageData,
        'component' | 'label' | 'detail' | 'cpuCores' | 'memMb'
    >[] = [...(current?.components ?? [])];

    // Servers that don't report their parts still report what builds take.
    if (
        current?.buildCpuCores != null &&
        !parts.some((part) => part.component === 'builds')
    ) {
        parts.push({
            component: 'builds',
            label: 'Builds',
            detail: 'Building new versions of your services',
            cpuCores: current.buildCpuCores,
            memMb: null,
        });
    }

    return [
        ...rows.values(),
        ...parts.map((part): UsageRow => ({
            key: `launchroom:${part.component}`,
            kind: 'launchroom',
            name: part.label,
            detail: part.detail,
            target: null,
            projectName: '',
            colorSlot: null,
            replicas: 0,
            rollingOut: false,
            draining: false,
            limitMb: null,
            cpuCores: part.cpuCores,
            memMb: part.memMb,
        })),
    ];
}

/** Largest first; not measured yet last, then by name. */
export function sortRows(rows: UsageRow[], resource: Resource): UsageRow[] {
    return [...rows].sort(
        (a, b) =>
            (amount(b, resource) ?? -1) - (amount(a, resource) ?? -1) ||
            a.name.localeCompare(b.name),
    );
}

/** The resource closer to its limit, which the list opens on. */
export function pressured(
    current: App.Data.Metrics.HostUsageNowData | null | undefined,
): Resource {
    return (current?.cpuPct ?? 0) > (current?.memPct ?? 0) ? 'cpu' : 'memory';
}

export function account(
    rows: UsageRow[],
    current: App.Data.Metrics.HostUsageNowData | null | undefined,
    cores: number | null,
    resource: Resource,
): Accounting {
    const named = rows.reduce(
        (sum, row) => sum + (amount(row, resource) ?? 0),
        0,
    );

    if (resource === 'memory') {
        const used = current?.memUsedMb ?? null;

        return {
            used,
            total: current?.memTotalMb ?? null,
            steal: 0,
            rest: Math.max(0, (used ?? 0) - named),
        };
    }

    const used =
        cores !== null && current?.cpuPct != null
            ? (current.cpuPct / 100) * cores
            : null;
    const steal =
        cores !== null && used !== null
            ? Math.min(used, ((current?.stealPct ?? 0) / 100) * cores)
            : 0;

    return {
        used,
        total: cores,
        steal,
        rest: Math.max(0, (used ?? 0) - steal - named),
    };
}
