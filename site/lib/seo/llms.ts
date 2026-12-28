import { githubUrl, installCommand, siteUrl } from '@/lib/shared';
import { pageFaq, whatIsLaunchroom } from './faq';
import { seoFamilies, seoUpdated } from './index';
import { questionGroups } from './questions';
import type { SeoFamilyInfo, SeoPage } from './types';

/*
 * The site part of /llms.txt and /llms-full.txt (docs/21 §8): what launchroom
 * is, the search pages and the questions page as Markdown, ahead of the docs.
 * Built from the same data as the pages, so the two never disagree.
 */

const url = (path: string) => `${siteUrl}${path}`;

const overview = `# launchroom

> ${whatIsLaunchroom}

- Website: ${siteUrl}
- Source code: ${githubUrl} (MIT license, no paid edition)
- Install: \`${installCommand}\`
- Skill for coding agents: \`npx skills add vantezzen/launchroom\`
- Needs: a Linux server with Docker, 2 vCPU and 4 GB of memory to start (2 GB minimum)
- Status: in active development. It runs our own production apps: 234 million requests in 30 days on one server for €12 a month (${url('/case-study')})
- Facts on these pages were checked in ${seoUpdated}`;

function pageIndexLine(family: SeoFamilyInfo, page: SeoPage): string {
    return `- [${page.metaTitle}](${url(`${family.path}/${page.slug}`)}): ${page.metaDescription}`;
}

/** The short index: overview, every search page with its description, then the docs index. */
export function siteLlmsIndex(): string {
    const families = seoFamilies.map(
        (f) => `## ${f.title}\n\n${f.hubDescription}\n\n${f.pages.map((p) => pageIndexLine(f, p)).join('\n')}`,
    );
    const questions = questionGroups
        .flatMap((g) => g.questions)
        .map((q) => `- [${q.q}](${url(`/questions#${q.id}`)})`)
        .join('\n');
    return [
        overview,
        `## Questions and answers\n\n${questions}`,
        ...families,
        `## Cost calculator\n\n- [Your platform bill on one server](${url('/cost-calculator')}): compares Heroku, Render, Railway, Fly.io and Laravel Cloud with one VPS running launchroom.`,
    ].join('\n\n');
}

function pageMarkdown(family: SeoFamilyInfo, page: SeoPage): string {
    const out: string[] = [`## ${page.title} (${url(`${family.path}/${page.slug}`)})`, page.lead];
    if (page.facts?.length) out.push(page.facts.map((f) => `- **${f.title}:** ${f.text}`).join('\n'));
    for (const s of page.sections) {
        out.push(`### ${s.title}`);
        if (s.body?.length) out.push(s.body.join('\n\n'));
        if (s.points?.length) out.push(s.points.map((p) => `- ${p}`).join('\n'));
    }
    if (page.comparison) {
        const rows = page.comparison.rows.map((r) => `| ${r.topic} | ${r.launchroom} | ${r.them} |`);
        out.push(
            `### launchroom and ${page.comparison.them}`,
            [`| | launchroom | ${page.comparison.them} |`, '|---|---|---|', ...rows].join('\n'),
        );
        if (page.comparison.note) out.push(page.comparison.note);
    }
    if (page.theyAreBetter?.length) {
        out.push(
            `### Where ${page.comparison?.them ?? page.label} is the better pick`,
            page.theyAreBetter.map((t) => `- ${t}`).join('\n'),
        );
    }
    if (page.steps) {
        out.push(
            `### ${page.steps.title}`,
            page.steps.items
                .map(
                    (s, i) =>
                        `${i + 1}. **${s.title}.** ${s.body}${s.code ? `\n\n   \`${s.code.split('\n').join('; ')}\`` : ''}`,
                )
                .join('\n'),
        );
    }
    out.push(
        '### Questions',
        pageFaq(family.family, page)
            .map((f) => `**${f.q}**\n${f.a}`)
            .join('\n\n'),
    );
    return out.join('\n\n');
}

/** Everything: overview, the questions with their answers, every search page in full. */
export function siteLlmsFull(): string {
    const questions = questionGroups.map(
        (g) =>
            `## ${g.title}\n\n` +
            g.questions
                .map(
                    (q) =>
                        `### ${q.q}\n\n${q.a.join('\n\n')}\n\n${q.links.map((l) => `- [${l.label}](${url(l.href)})`).join('\n')}`,
                )
                .join('\n\n'),
    );
    const pages = seoFamilies.flatMap((f) => [`# ${f.title}`, ...f.pages.map((p) => pageMarkdown(f, p))]);
    return [overview, '# Questions and answers', ...questions, ...pages].join('\n\n');
}
