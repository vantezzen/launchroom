import type { MDXComponents } from 'mdx/types';
import { Comparison } from '@/components/changelog/comparison';
import { Stat, Stats } from '@/components/changelog/stat';
import { getMDXComponents } from '@/components/mdx';
import { YouTubeVideo } from '@/components/youtube-video';

/** Components a changelog post can use, on top of the docs' (docs/21 §9). */
export function getChangelogMDXComponents(components?: MDXComponents) {
    return getMDXComponents({
        Comparison,
        Stat,
        Stats,
        YouTubeVideo,
        ...components,
    });
}
