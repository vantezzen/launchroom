import { Head } from '@inertiajs/react';
import { DnsConnectionSettings } from '@/features/domains/cloudflare-connection';
import SettingsLayout from '@/features/settings/settings-layout';

type Props = App.Data.Dns.DnsSettingsPageData;

/** Settings → DNS (D156, docs/05 §5.1): the team's Cloudflare connection. */
export default function DnsSettings(props: Props) {
    return (
        <>
            <Head title="DNS" />
            <DnsConnectionSettings page={props} />
        </>
    );
}

DnsSettings.layout = SettingsLayout;
