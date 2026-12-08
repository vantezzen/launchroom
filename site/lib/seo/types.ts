/**
 * Search landing pages (docs/21 §8): comparison, migration, self-host and
 * framework pages, each rendered from one record by a shared template
 * (components/marketing/seo-page.tsx). Text fields are plain strings;
 * `backticks` render as inline code.
 */

export type SeoFamily = 'alternatives' | 'migrate' | 'self-host' | 'deploy';

/** A fixed set of visuals the template knows how to draw. */
export type SeoVisual =
    | { kind: 'screenshot'; id: string }
    | { kind: 'connect' }
    | { kind: 'join' }
    | { kind: 'servers' }
    | { kind: 'preview' }
    | { kind: 'stack'; services: StackService[] };

/** A service on the drawn canvas of a self-host page. */
export type StackService = {
    name: string;
    subtitle: string;
    kind: 'app' | 'image' | 'database' | 'worker' | 'cron' | 'bucket';
    /** Shown on the card: "Public at your domain", "Backed up daily". */
    note?: string;
};

export type SeoSection = {
    title: string;
    /** Paragraphs. */
    body?: string[];
    points?: string[];
};

export type ComparisonRow = {
    topic: string;
    launchroom: string;
    them: string;
};

export type SeoStep = {
    title: string;
    body: string;
    code?: string;
};

export type SeoLink = { href: string; label: string };

export type SeoPage = {
    slug: string;
    /** <title> without the site suffix, at most about 60 characters. */
    metaTitle: string;
    /** About 150 characters. */
    metaDescription: string;
    /** Small label above the title. */
    label: string;
    title: string;
    lead: string;
    visual: SeoVisual;
    /** Short facts in a grid under the hero. */
    facts?: Array<{ title: string; text: string }>;
    sections: SeoSection[];
    comparison?: { them: string; note?: string; rows: ComparisonRow[] };
    /** Where the other product is the better pick. Comparison pages only. */
    theyAreBetter?: string[];
    steps?: { title: string; items: SeoStep[] };
    faq: Array<{ q: string; a: string }>;
    docs: SeoLink[];
    /** Slugs of the same family to link at the end; filled from the family when empty. */
    related?: string[];
};

export type SeoFamilyInfo = {
    family: SeoFamily;
    path: `/${string}`;
    /** Hub page heading and nav label. */
    title: string;
    navLabel: string;
    hubDescription: string;
    pages: SeoPage[];
};
