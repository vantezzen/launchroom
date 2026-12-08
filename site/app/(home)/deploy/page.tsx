import { FamilyHub, familyHubMetadata } from '@/components/marketing/seo-routes';

export const metadata = familyHubMetadata('deploy');

export default function Page() {
    return <FamilyHub family="deploy" />;
}
