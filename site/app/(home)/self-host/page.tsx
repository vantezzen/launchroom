import { FamilyHub, familyHubMetadata } from '@/components/marketing/seo-routes';

export const metadata = familyHubMetadata('self-host');

export default function Page() {
    return <FamilyHub family="self-host" />;
}
