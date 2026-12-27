import { describe, expect, it } from 'vitest';
import { account, pressured, sortRows, usageRows } from './usage-rows';

type Metrics = App.Data.Metrics.ServerMetricsData;
type Now = App.Data.Metrics.HostUsageNowData;

const now = {
    cpuPct: 96,
    stealPct: 5,
    memPct: 61,
    memUsedMb: 5000,
    memTotalMb: 8192,
    buildCpuCores: 0.4,
    components: [
        {
            component: 'web_traffic',
            label: 'Web traffic',
            detail: 'Answers requests',
            cpuCores: 1.6,
            memMb: 240,
        },
    ],
} as unknown as Now;

const service = (id: string, cpu: number | null, mem: number | null) => ({
    serviceId: id,
    serviceName: id,
    environmentId: 'env_1',
    environmentName: 'production',
    projectId: 'prj_1',
    projectName: 'shop',
    colorSlot: 2,
    currentCpuCores: cpu,
    currentMemMb: mem,
});

const workload = (id: string, active = true) => ({
    serviceId: id,
    serviceName: id,
    environmentId: 'env_1',
    environmentName: 'production',
    projectId: 'prj_1',
    projectName: 'shop',
    active,
    role: 'serving',
    memoryMb: 512,
});

const metrics = {
    current: now,
    services: [
        service('web', 0.7, 400),
        service('db', 0.2, 2000),
        service('gone', null, null),
    ],
} as unknown as Metrics;
const workloads = [
    workload('web'),
    workload('web', false),
    workload('db'),
    workload('new'),
] as unknown as App.Data.Servers.ServerWorkloadData[];

describe('what runs here', () => {
    it('names services and launchroom’s parts, and adds up to the total', () => {
        const rows = usageRows(workloads, metrics);

        expect(sortRows(rows, 'cpu').map((row) => row.name)).toEqual([
            'Web traffic',
            'web',
            'Builds',
            'db',
            'new',
        ]);
        expect(sortRows(rows, 'memory')[0].name).toBe('db');
        expect(rows.find((row) => row.name === 'web')).toMatchObject({
            detail: 'shop / production',
            replicas: 2,
            rollingOut: true,
            limitMb: 1024,
        });

        const cpu = account(rows, now, 4, 'cpu');
        const named = rows.reduce((sum, row) => sum + (row.cpuCores ?? 0), 0);

        expect(named + cpu.steal + cpu.rest).toBeCloseTo(cpu.used ?? 0);
        expect(cpu.used).toBeCloseTo(3.84);
        expect(account(rows, now, 4, 'memory').rest).toBe(5000 - 2640);
    });

    it('never shows a negative rest', () => {
        const rows = usageRows(workloads, metrics);

        expect(
            account(rows, { ...now, cpuPct: 10, memUsedMb: 100 }, 4, 'cpu')
                .rest,
        ).toBe(0);
        expect(account(rows, undefined, null, 'cpu')).toMatchObject({
            used: null,
            rest: 0,
        });
    });

    it('opens on the resource closer to its limit', () => {
        expect(pressured(now)).toBe('cpu');
        expect(pressured({ ...now, cpuPct: 20 })).toBe('memory');
        expect(pressured(null)).toBe('memory');
    });
});
