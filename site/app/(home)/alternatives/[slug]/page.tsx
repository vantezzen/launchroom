import { FamilyPage, familyPageMetadata, familyStaticParams } from '@/components/marketing/seo-routes';

export const dynamicParams = false;

export function generateStaticParams() {
    return familyStaticParams('alternatives');
}

export async function generateMetadata({ params }: PageProps<'/alternatives/[slug]'>) {
    return familyPageMetadata('alternatives', (await params).slug);
}

export default async function Page({ params }: PageProps<'/alternatives/[slug]'>) {
    return <FamilyPage family="alternatives" slug={(await params).slug} />;
}
