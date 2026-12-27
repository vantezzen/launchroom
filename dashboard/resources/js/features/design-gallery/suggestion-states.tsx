import { StorageSuggestion } from '@/features/storage/suggestion';

type Suggestion = App.Data.Storage.StorageSuggestionData;

const GB = 1024 ** 3;

const base: Suggestion = {
    instanceId: 'ins_umami',
    service: 'umami-db',
    kind: 'move',
    title: 'Move umami-db to fast-disk',
    text: 'It takes 180 GB of server-1’s built-in disk, which will be full in about 3 days. fast-disk has 700 GB free after the move. umami-db is down for about 1 to 6 minutes while it moves.',
    serverId: 'srv_1',
    target: 'sto_fast',
    targetName: 'fast-disk',
    freeAfterBytes: 700 * GB,
    volumes: null,
    reclaimableBytes: null,
    sizeBytes: null,
    maintenanceHref: null,
    guide: null,
    guideProvider: null,
    unavailable: null,
};
const add: Suggestion = {
    ...base,
    kind: 'add_storage',
    title: 'Add storage for umami-db',
    text: 'It takes 180 GB of server-1’s built-in disk, which is 84% full. Nothing else on server-1 has enough room. A disk with 300 GB or more does.',
    target: null,
    targetName: null,
    freeAfterBytes: null,
    sizeBytes: 300 * GB,
    guide: 'servers/storage-hetzner',
    guideProvider: 'Hetzner',
};

const STATES: [string, Suggestion][] = [
    [
        'Clean up first',
        {
            ...base,
            kind: 'clean_up',
            title: 'Clean up umami-db first',
            text: 'It takes 180 GB of server-1’s built-in disk, which is 84% full. About 70 GB of that is unused space in its tables. Cleaning up gives it back to the disk, while a move would copy it along.',
            target: null,
            targetName: null,
            freeAfterBytes: null,
            reclaimableBytes: 70 * GB,
            maintenanceHref: '#',
        },
    ],
    ['A fast disk has room', base],
    [
        'A fast disk has room, and nobody checked for unused space',
        {
            ...base,
            text: `${base.text} Check for unused space first: a cleanup may be enough.`,
            maintenanceHref: '#',
        },
    ],
    [
        'Only network storage has room',
        {
            ...add,
            kind: 'unsuitable',
            title: 'Add a disk for umami-db',
            text: 'It takes 180 GB of server-1’s built-in disk, which is 84% full. nas has room, but databases are slower on network storage and stop while the network is away. Better get an attached disk with 300 GB or more.',
            target: 'sto_nas',
            targetName: 'nas',
            freeAfterBytes: 3000 * GB,
        },
    ],
    ['Nothing has room', add],
    [
        'No guide for the provider, and Docker is too old',
        {
            ...add,
            guide: 'servers/storage-other',
            guideProvider: null,
            unavailable: 'Update Docker to version 26 or newer to use Storage',
        },
    ],
];

/** D170: what to do about a service on a disk that is filling up. */
export function SuggestionStates() {
    return STATES.map(([name, suggestion]) => (
        <div key={name} className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">
                Suggestion: {name}
            </p>
            <StorageSuggestion suggestion={suggestion} />
        </div>
    ));
}
