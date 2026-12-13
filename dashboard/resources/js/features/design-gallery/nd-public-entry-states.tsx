import type { ReactNode } from 'react';
import {
    PublicEntryDomainNotice,
    PublicEntryExplainer,
    PublicEntryNotice,
    PublicEntryProgress,
} from '@/features/servers/public-entry';

/**
 * D151: a public server in front of servers at home. The note on a home
 * server the internet can't reach (with and without a public server of the
 * team that could serve instead), the entry while it is checked, blocked
 * and after it took the traffic, the note above a service's domains, and
 * Add server's "Public server in front" step. Sample data; nothing posts.
 */

export const title = 'Public server in front (servers behind NAT)';

const home: App.Data.Servers.PublicEntryServerData = {
    id: 'srv_home',
    name: 'home-1',
    url: '#',
    atHome: true,
};

const vps: App.Data.Servers.PublicEntryServerData = {
    id: 'srv_vps',
    name: 'vps-1',
    url: '#',
    atHome: false,
};

const base: App.Data.Servers.PublicEntryData = {
    needed: true,
    hidden: [home],
    entry: null,
    entryStatus: null,
    entryError: null,
    candidate: null,
    keepsDashboard: null,
    addUrl: '#',
};

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex max-w-2xl flex-col gap-2">
            <span className="type-small text-muted-foreground">{label}</span>
            {children}
        </div>
    );
}

export default function NdPublicEntryStates() {
    return (
        <div className="flex flex-col gap-8">
            <State label="Server page: a home server the internet can’t reach">
                <PublicEntryNotice serverId="srv_home" entry={base} />
            </State>
            <State label="Server page: another server of the team could serve instead">
                <PublicEntryNotice
                    serverId="srv_home"
                    entry={{
                        ...base,
                        candidate: {
                            id: 'srv_cloud',
                            name: 'cloud-1',
                            url: '#',
                            atHome: false,
                        },
                    }}
                />
            </State>
            <State label="Public server: checking from outside">
                <PublicEntryNotice
                    serverId="srv_vps"
                    entry={{
                        ...base,
                        needed: true,
                        entry: vps,
                        entryStatus: 'checking',
                    }}
                />
            </State>
            <State label="Public server: ports closed at the provider">
                <PublicEntryNotice
                    serverId="srv_vps"
                    entry={{
                        ...base,
                        entry: vps,
                        entryStatus: 'unreachable',
                        entryError: 'nothing answered on port 80 in time',
                    }}
                />
            </State>
            <State label="Public server: took the traffic (dashboard stays at home)">
                <PublicEntryNotice
                    serverId="srv_vps"
                    entry={{
                        ...base,
                        needed: false,
                        entry: vps,
                        entryStatus: 'moved',
                        keepsDashboard: 'home-1',
                    }}
                />
            </State>
            <State label="Domains: nothing can serve them">
                <PublicEntryDomainNotice entry={base} />
            </State>
            <State label="Domains: a public server is being set up">
                <PublicEntryDomainNotice
                    entry={{
                        ...base,
                        needed: false,
                        entry: vps,
                        entryStatus: 'checking',
                    }}
                />
            </State>
            <State label="Add server: Public server in front">
                <PublicEntryExplainer entry={base} />
            </State>
            <State label="Add server: after it connected">
                <div className="flex flex-col gap-3">
                    <PublicEntryProgress
                        name="vps-1"
                        status="checking"
                        error={null}
                    />
                    <PublicEntryProgress
                        name="vps-1"
                        status="moved"
                        error={null}
                    />
                </div>
            </State>
        </div>
    );
}
