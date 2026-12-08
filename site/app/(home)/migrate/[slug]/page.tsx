import { FamilyPage, familyPageMetadata, familyStaticParams } from '@/components/marketing/seo-routes';

export const dynamicParams = false;

export function generateStaticParams() {
    return familyStaticParams('migrate');
}

export async function generateMetadata({ params }: PageProps<'/migrate/[slug]'>) {
    return familyPageMetadata('migrate', (await params).slug);
}

export default async function Page({ params }: PageProps<'/migrate/[slug]'>) {
    return <FamilyPage family="migrate" slug={(await params).slug} />;
}
