import { describe, expect, it } from 'vite-plus/test';
import { nextSteps } from './trace-next';
import type { RequestTrace } from './trace-model';

const service = {
    id: 'svc_1',
    name: 'web',
    logo: null,
    kind: 'app',
    projectId: 'prj_1',
    projectName: 'shop',
    environmentId: 'env_1',
    environmentName: 'production',
    href: '/p/prj_1/env_1/s/svc_1',
};

function trace(fields: Partial<RequestTrace>): RequestTrace {
    return {
        status: 200,
        origin: 'app',
        failure: null,
        service,
        ...fields,
    } as RequestTrace;
}

describe('nextSteps', () => {
    it('sends an unhealthy service to its deployments tab, where the why card is', () => {
        const steps = nextSteps(
            trace({
                status: 503,
                origin: 'upstream_failure',
                failure: 'no_healthy_upstream',
            }),
        );

        expect(steps.map((s) => s.title)).toEqual([
            'See why web is unhealthy',
            'Open web',
        ]);
        expect(steps[0].href).toBe('/p/prj_1/env_1/s/svc_1/deployments');
    });

    it('names a refused connection', () => {
        const [first] = nextSteps(
            trace({
                status: 502,
                origin: 'upstream_failure',
                failure: 'refused',
            }),
        );

        expect(first.title).toBe('See why web isn’t answering');
        expect(first.line).toContain('port');
    });

    it('offers Start for a stopped service and recent deploys for a server error', () => {
        expect(
            nextSteps(trace({ status: 503, origin: 'stopped' }))[0].title,
        ).toBe('Start web');
        expect(nextSteps(trace({ status: 500 }))[0].title).toBe(
            'web’s recent deploys',
        );
    });

    it('stays empty for a request that went fine, the firewall and no service', () => {
        expect(nextSteps(trace({}))).toEqual([]);
        expect(nextSteps(trace({ status: 403, origin: 'firewall' }))).toEqual(
            [],
        );
        expect(nextSteps(trace({ status: 404, service: null }))).toEqual([]);
    });
});
