import { listNames, plural } from '@/lib/format';

type Counts = App.Data.Security.BotCheckCountsData;

/**
 * What the domains' bot protection did (D158), in one line for the Web
 * firewall pages; null while no domain has it and nothing was counted.
 * `period` finishes "in the …" ("last 7 days").
 */
export function botCheckLine(counts: Counts, period: string): string | null {
    const total =
        counts.challenged +
        counts.passed +
        counts.failed +
        counts.crawler +
        counts.detected;

    if (counts.domains === 0 && total === 0) {
        return null;
    }

    const lead =
        counts.domains > 0
            ? `Bot protection covers ${plural(counts.domains, 'domain')}`
            : 'Bot protection';

    if (total === 0) {
        return `${lead}. No visitor saw the check in the ${period}.`;
    }

    const n = (value: number) => value.toLocaleString('en');
    const parts: string[] = [];

    if (counts.challenged > 0) {
        parts.push(`${n(counts.challenged)} challenged`);
    }

    if (counts.passed > 0) {
        parts.push(`${n(counts.passed)} passed`);
    }

    if (counts.failed > 0) {
        parts.push(`${n(counts.failed)} failed`);
    }

    if (counts.crawler > 0) {
        parts.push(plural(counts.crawler, 'search engine visit'));
    }

    const seen = parts.length > 0 ? listNames(parts) : null;
    const logged =
        counts.detected > 0
            ? `${seen === null ? 'in log only it' : 'in log only'} would have shown the check ${counts.detected === 1 ? 'once' : `${n(counts.detected)} times`}`
            : null;

    return `${lead}: ${[seen, logged].filter((part) => part !== null).join(', and ')} in the ${period}.`;
}
