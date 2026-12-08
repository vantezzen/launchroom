import { source } from '@/lib/source';
import { DocsLayout } from 'fumadocs-ui/layouts/docs';
import { baseOptions } from '@/lib/layout.shared';
import { DocsCopyTracker } from '@/components/docs-copy-tracker';

export default function Layout({ children }: LayoutProps<'/docs'>) {
    return (
        <DocsLayout tree={source.getPageTree()} {...baseOptions()}>
            {children}
            <DocsCopyTracker />
        </DocsLayout>
    );
}
