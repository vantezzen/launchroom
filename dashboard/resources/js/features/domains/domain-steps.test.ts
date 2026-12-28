import { expect, test } from 'vite-plus/test';
import {
    certificateStep,
    edgeStep,
    overall,
    summarizeDomains,
} from './domain-steps';

type Domain = App.Data.Canvas.DomainData;

const domain = (extra: Partial<Domain> = {}): Domain =>
    ({
        hostname: 'shop.example.com',
        kind: 'generated',
        staged: false,
        redirect: null,
        verification: null,
        certificate: { status: 'issued', warning: null, expiresAt: null },
        ...extra,
    }) as unknown as Domain;
const edges = [
    { name: 'server-1', status: 'online' },
] as App.Data.Canvas.EdgeServerData[];

test('HTTPS promises nothing while DNS isn’t there', () => {
    const pending = domain({
        certificate: {
            status: 'pending',
            error: null,
        } as Domain['certificate'],
    });

    expect(certificateStep(pending, false)).toMatchObject({
        state: 'idle',
        title: 'Waiting for DNS',
    });
    expect(certificateStep(pending, true).title).toBe('Being issued');
});

test('without a port a domain is never called live', () => {
    const live = { state: 'active', title: 'ok' } as const;

    expect(edgeStep({ edges, noPort: true })).toMatchObject({
        state: 'warning',
        title: 'No port set',
    });
    expect(edgeStep({ edges }).title).toBe('Served by server-1');
    expect(edgeStep({ edges, staged: true }).state).toBe('staged');
    expect(overall(domain(), live, live, true).label).toBe('No port set');
    expect(summarizeDomains([domain()], true).sentence).toBe(
        '1 has no port to send visitors to.',
    );
    expect(summarizeDomains([domain()]).sentence).toBe('Live with HTTPS.');
});
