import { FamilyPage, familyPageMetadata, familyStaticParams } from '@/components/marketing/seo-routes';

export const dynamicParams = false;

export function generateStaticParams() {
    return familyStaticParams('deploy');
}

export async function generateMetadata({ params }: PageProps<'/deploy/[slug]'>) {
    return familyPageMetadata('deploy', (await params).slug);
}

export default async function Page({ params }: PageProps<'/deploy/[slug]'>) {
    return <FamilyPage family="deploy" slug={(await params).slug} />;
}
