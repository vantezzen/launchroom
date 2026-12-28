import { expect, test } from 'vite-plus/test';
import { canConnect } from './connect';

type Node = App.Data.Canvas.CanvasNodeData;

const node = (kind: App.Enums.ServiceKind, extra: Partial<Node> = {}): Node =>
    ({ id: `svc_${kind}`, kind, removed: false, ...extra }) as Node;
const web = node('app');

test.each(['database', 'image', 'bucket', 'external'] as const)(
    'an app connects to a service of kind %s',
    (kind) => {
        expect(canConnect(web, node(kind), [])).toBe(true);
    },
);

test.each(['worker', 'cron'] as const)('a %s has no address', (kind) => {
    expect(canConnect(web, node(kind), [])).toBe(false);
    expect(canConnect(node(kind), node('bucket'), [])).toBe(true);
});

test('an external service connects to nothing', () => {
    expect(canConnect(node('external'), node('database'), [])).toBe(false);
});

test('not to itself, a removed service or one it is connected to', () => {
    expect(canConnect(web, web, [])).toBe(false);
    expect(canConnect(web, node('bucket', { removed: true }), [])).toBe(false);
    expect(
        canConnect(web, node('bucket'), [
            {
                type: 'connection',
                source: web.id,
                target: 'svc_bucket',
            } as App.Data.Canvas.CanvasEdgeData,
        ]),
    ).toBe(false);
});
