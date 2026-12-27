import type { ReactNode } from 'react';
import { StorageTopology } from '@/features/storage/storage-topology';

type Storage = App.Data.Storage.StorageData;
type Seen = App.Data.Storage.StorageServerData;
type Host = App.Data.Storage.StorageHostData;

const GB = 1024 ** 3;

/** Storage topology: the setups it has to stay readable in. */
export function TopologyStates({
    base,
    host,
    seen,
    block: Block,
}: {
    base: Storage;
    host: (name: string, extra?: Partial<Host>) => Host;
    seen: (name: string, state?: App.Enums.Storage.StorageState | null) => Seen;
    block: (props: { name: string; children: ReactNode }) => ReactNode;
}) {
    const disk = (name: string, on: Seen, extra: Partial<Storage> = {}) => ({
        ...base,
        id: `sto_t_${name}`,
        name,
        servers: [on],
        ...extra,
    });
    const nas = (name: string, on: Seen[], extra: Partial<Storage> = {}) => ({
        ...base,
        id: `sto_t_${name}`,
        name,
        type: 'network' as const,
        shared: true,
        servers: on,
        totalBytes: 4000 * GB,
        freeBytes: 2650 * GB,
        services: base.services.slice(0, 1),
        ...extra,
    });
    const two = [host('web-1'), host('web-2')];
    const setups: [string, string, Storage[], Host[]][] = [
        [
            'shared',
            '2 servers, 1 network storage',
            [nas('nas', [seen('web-1'), seen('web-2')])],
            two,
        ],
        [
            'disks',
            '1 server, 2 disks',
            [
                disk('data-disk', seen('web-1')),
                disk('fast-disk', seen('web-1'), {
                    services: [],
                    freeBytes: 30 * GB,
                }),
            ],
            [host('web-1')],
        ],
        [
            'mix',
            '5 servers',
            [
                disk('postgres-disk', seen('fra-1')),
                disk('media-disk', seen('fra-1')),
                disk('ams-data', seen('ams-1')),
                nas('office-nas', [
                    seen('fra-1'),
                    seen('fra-2'),
                    seen('ams-1'),
                ]),
                nas('archive', [seen('ams-1'), seen('hel-1')]),
            ],
            ['ams-1', 'fra-1', 'fra-2', 'hel-1', 'home-1'].map((name) =>
                host(name),
            ),
        ],
        [
            'problems',
            'An offline server, a missing disk, network storage that answers one server',
            [
                disk('data-disk', seen('web-1', 'missing')),
                disk('media-disk', seen('web-2')),
                nas('nas', [
                    seen('web-1'),
                    seen('web-3', 'missing'),
                    seen('web-2'),
                ]),
            ],
            [
                host('web-1'),
                host('web-2', { online: false, status: 'unreachable' }),
                host('web-3'),
            ],
        ],
        [
            'states',
            'The same disk on two servers, read-only, connecting',
            [
                disk('shared-disk', seen('web-1'), { conflict: ['web-2'] }),
                disk('camera-disk', seen('web-3', 'read_only')),
                nas('new-nas', [{ ...seen('web-3', null), connecting: true }]),
            ],
            [host('web-1'), host('web-2'), host('web-3')],
        ],
        [
            'long',
            'Long names',
            [
                disk(
                    'customer-uploads-and-generated-invoices',
                    seen('production-web-server-frankfurt-01'),
                ),
                nas('synology-rackstation-in-the-basement', [
                    seen('production-web-server-frankfurt-01'),
                    seen('staging-and-preview-environments', 'missing'),
                ]),
            ],
            [
                host('production-web-server-frankfurt-01'),
                host('staging-and-preview-environments'),
            ],
        ],
    ];

    return setups.map(([id, name, storages, hosts]) => (
        <Block key={id} name={`Storage topology: ${name}`}>
            <div id={`topology-${id}`}>
                <StorageTopology storages={storages} hosts={hosts} />
            </div>
        </Block>
    ));
}
