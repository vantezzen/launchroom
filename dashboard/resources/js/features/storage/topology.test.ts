import { describe, expect, test } from 'vite-plus/test';
import { inOrder } from './format';
import type { Host, Storage } from './format';
import { storageTopology } from './topology';

const seen = (name: string, extra: object = {}) => ({
    id: name,
    name,
    state: 'ready',
    connecting: false,
    connectFailure: null,
    inUse: true,
    asksPublic: false,
    ...extra,
});
const storage = (name: string, servers: object[], extra: object = {}) =>
    ({
        id: name,
        name,
        type: 'disk',
        status: 'ready',
        conflict: [],
        testing: false,
        totalBytes: 100,
        freeBytes: 50,
        servers,
        ...extra,
    }) as unknown as Storage;
const host = (name: string, online = true) =>
    ({ id: name, name, online }) as unknown as Host;

describe('storageTopology', () => {
    test('nothing is connected while servers only have their built-in disk', () => {
        expect(storageTopology([], [host('a'), host('b')]).lines).toEqual([]);
    });

    test('servers with more storage come first, storages in the order of their servers', () => {
        const { servers, disks, network } = storageTopology(
            [
                storage('d-c', [seen('c')]),
                storage('d-b', [seen('b')]),
                storage('nas', [seen('b'), seen('c')], { type: 'network' }),
            ],
            [host('a'), host('b'), host('c')],
        );
        expect(servers.map((item) => item.name)).toEqual(['b', 'c', 'a']);
        expect(disks.map((item) => item.name)).toEqual(['d-b', 'd-c']);
        expect(network.map((item) => item.name)).toEqual(['nas']);
    });

    test('each line says how that server is connected', () => {
        const kinds = (item: Storage, hosts = [host('a'), host('b')]) =>
            storageTopology([item], hosts).lines.map(({ kind, label }) => [
                kind,
                label,
            ]);

        expect(
            kinds(
                storage('nas', [seen('a'), seen('b', { state: 'missing' })], {
                    type: 'network',
                }),
            ),
        ).toEqual([
            ['connected', 'Connected'],
            ['lost', 'Doesn’t answer'],
        ]);
        expect(
            kinds(storage('d', [seen('a', { state: 'read_only' })])),
        ).toEqual([['read_only', 'Read-only']]);
        expect(
            kinds(storage('d', [seen('a', { state: null, connecting: true })])),
        ).toEqual([['waiting', 'Connecting']]);
        expect(kinds(storage('d', [seen('a')]), [host('a', false)])).toEqual([
            ['offline', 'a is offline'],
        ]);
        // The second server reports the disk, but it isn't one of its servers.
        expect(kinds(storage('d', [seen('a')], { conflict: ['b'] }))).toEqual([
            ['conflict', 'On two servers'],
            ['conflict', 'On two servers'],
        ]);
    });
});

test('cards: what is broken, then each server with its disks, then network storage', () => {
    const names = inOrder({
        storages: [
            storage('nas', [seen('a')], { type: 'network' }),
            storage('d-b', [seen('b')]),
            storage('gone', [seen('b', { state: 'missing' })]),
        ],
        servers: [host('a'), host('b')],
    }).map((item) => ('host' in item ? item.host.name : item.storage.name));
    expect(names).toEqual(['gone', 'a', 'b', 'd-b', 'nas']);
});
