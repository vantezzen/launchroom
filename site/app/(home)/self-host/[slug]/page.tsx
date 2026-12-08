import { FamilyPage, familyPageMetadata, familyStaticParams } from '@/components/marketing/seo-routes';

export const dynamicParams = false;

export function generateStaticParams() {
    return familyStaticParams('self-host');
}

export async function generateMetadata({ params }: PageProps<'/self-host/[slug]'>) {
    return familyPageMetadata('self-host', (await params).slug);
}

export default async function Page({ params }: PageProps<'/self-host/[slug]'>) {
    return <FamilyPage family="self-host" slug={(await params).slug} />;
}
