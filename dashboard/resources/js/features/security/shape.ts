import type { StatusState } from '@/components/status';
import { plural } from '@/lib/format';

type Investigation = App.Data.Security.FindingInvestigationData | null;
type FixGroup = App.Data.Security.FixGroupData;
type FixService = App.Data.Security.FixGroupServiceData;

/**
 * The card's title, the fix as an instruction (docs/22 §9.2 part 2):
 * "Update next to 15.5.24", or "No fixed version of next yet".
 */
export function fixTitle(group: FixGroup): string {
    return group.fixedVersion
        ? `Update ${group.package} to ${group.fixedVersion}`
        : `No fixed version of ${group.package} yet`;
}

/**
 * Groups in the order the server ranked them, split into the ones that
 * touch production and the ones only in other environments (staging and
 * the like), which the page shows quieter and later.
 */
export function splitByProduction(groups: FixGroup[]): {
    production: FixGroup[];
    other: FixGroup[];
} {
    return {
        production: groups.filter((g) => g.production),
        other: groups.filter((g) => !g.production),
    };
}

/**
 * The one investigation result worth putting on the card: concerning
 * findings first, then things to review, naming the service ("2
 * concerning findings in node-hello"). Null when every check came back
 * clean, couldn't run or hasn't run: those stay in the service rows.
 */
export function worstVerdict(
    services: FixService[],
): { state: StatusState; text: string; more: number } | null {
    for (const state of ['failed', 'warning'] as const) {
        const hits = services.filter((s) => {
            const verdict = verdictOf(s.investigation);

            return (
                verdict.state === state &&
                !/couldn.t be checked/i.test(verdict.title)
            );
        });

        if (hits.length > 0) {
            const first = hits[0];
            const verdict = verdictOf(first.investigation);
            const title =
                state === 'failed'
                    ? verdict.title.replace(/ in the container$/, '')
                    : verdict.title;

            return {
                state,
                text: `${title} in ${first.service.name}`,
                more: hits.length - 1,
            };
        }
    }

    return null;
}

type Verdict = {
    state: StatusState;
    /** Short headline: "Nothing unusual found". */
    title: string;
    /** The other summary sentences ("37 requests matched …"). */
    detail: string | null;
    at: string | null;
};

/**
 * An investigation's card summary as a readable verdict (docs/22 §7.5).
 * The sentences come from `InvestigationReport::summary()`; the first one
 * says what the container check found.
 */
export function verdictOf(investigation: Investigation): Verdict {
    if (!investigation) {
        return {
            state: 'idle',
            title: 'Not investigated yet',
            detail: null,
            at: null,
        };
    }

    if (investigation.status === 'running') {
        return {
            state: 'progress',
            title: 'Checking the container',
            detail: null,
            at: investigation.startedAt,
        };
    }

    const at = investigation.finishedAt ?? investigation.startedAt;
    const [first = '', ...rest] = investigation.summary;
    const others = (sentences: string[]) =>
        sentences.length > 0 ? sentences.join(' ') : null;
    const concerning = /(\d[\d,]*) concerning (findings?)/.exec(first);
    const notable = /(\d[\d,]*) (things?) (?:to review|worth a look)/.exec(
        first,
    );

    if (concerning) {
        return {
            state: 'failed',
            title: `${concerning[1]} concerning ${concerning[2]} in the container`,
            detail: others(rest),
            at,
        };
    }

    if (notable) {
        return {
            state: 'warning',
            title: `${notable[1]} ${notable[2]} to review`,
            detail: others(rest),
            at,
        };
    }

    if (/nothing unusual/i.test(first)) {
        return {
            state: 'active',
            title: 'Nothing unusual found',
            detail: others(rest),
            at,
        };
    }

    if (/couldn.t be checked/i.test(first)) {
        return {
            state: 'warning',
            title: 'The container couldn’t be checked',
            detail: others(rest),
            at,
        };
    }

    return {
        state: 'idle',
        title: 'Checked',
        detail: others(investigation.summary),
        at,
    };
}

/**
 * The investigation result most of a group's services share ("The
 * container couldn't be checked" in 12 of 13), said once above the rows
 * instead of on each one. Null under three services or without a majority.
 */
export function commonVerdict(
    services: FixService[],
): { state: StatusState; title: string; count: number } | null {
    if (services.length < 3) {
        return null;
    }

    const counts = new Map<string, number>();

    for (const s of services) {
        const { title } = verdictOf(s.investigation);
        counts.set(title, (counts.get(title) ?? 0) + 1);
    }

    const [title, count] = [...counts.entries()].sort((a, b) => b[1] - a[1])[0];

    if (count * 2 <= services.length) {
        return null;
    }

    const sample = services.find(
        (s) => verdictOf(s.investigation).title === title,
    );

    return {
        state: verdictOf(sample?.investigation ?? null).state,
        title,
        count,
    };
}

/**
 * The hero's verdict in the words table's terms: "4 security updates"
 * when every thing to fix has a fixed version, else "4 things to fix"
 * (a known exploited package without a fix yet isn't an update).
 */
export function fixVerdict(groups: FixGroup[]): string {
    const n = groups.length;

    if (n === 0) {
        return 'No action needed';
    }

    return groups.every((g) => g.fixedVersion !== null)
        ? `${n} security ${n === 1 ? 'update' : 'updates'}`
        : `${n} ${n === 1 ? 'thing' : 'things'} to fix`;
}

export type ProjectNeed = { id: string; name: string; count: number };

/**
 * "Your apps": the projects with something to fix and how many things to
 * fix touch each (one per package, like the hero's count), most first.
 */
export function projectsNeedingFixes(groups: FixGroup[]): ProjectNeed[] {
    const byId = new Map<string, ProjectNeed>();

    for (const group of groups) {
        const seen = new Set<string>();

        for (const { service } of group.services) {
            if (seen.has(service.projectId)) {
                continue;
            }

            seen.add(service.projectId);
            const need = byId.get(service.projectId) ?? {
                id: service.projectId,
                name: service.projectName,
                count: 0,
            };
            need.count += 1;
            byId.set(service.projectId, need);
        }
    }

    return [...byId.values()].sort(
        (a, b) => b.count - a.count || a.name.localeCompare(b.name),
    );
}

type Check = App.Data.Security.FindingCheckData;

/**
 * The evaluated rules as what makes a finding riskier (the rule holds:
 * public, reachable over the network, runs with the app) and what makes
 * it safer (it doesn't). A4, "a fixed version exists", is the fix, shown
 * in How to fix, so it is neither.
 */
export function riskFactors(checks: Check[]): {
    riskier: Check[];
    safer: Check[];
} {
    const relevant = checks.filter((check) => check.rule !== 'A4');

    return {
        riskier: relevant.filter((check) => check.passed),
        safer: relevant.filter((check) => !check.passed),
    };
}

type ServiceRef = App.Data.Security.SecurityServiceRefData;

/** Services grouped by project (first seen order), for "Also in 40 services". */
export function byProject(
    services: ServiceRef[],
): { project: string; services: ServiceRef[] }[] {
    const groups = new Map<
        string,
        { project: string; services: ServiceRef[] }
    >();

    for (const service of services) {
        const group = groups.get(service.projectId) ?? {
            project: service.projectName,
            services: [],
        };
        group.services.push(service);
        groups.set(service.projectId, group);
    }

    return [...groups.values()];
}

type AutomaticFixes = App.Data.Security.AutomaticFixesData;
type AutomaticFix = App.Data.Security.AutomaticFixData;

/**
 * The "Fixed automatically" headline and its quiet facts (docs/22 §9.2, D140):
 * "7 vulnerabilities in 3 services" with "In the last 30 days", then the
 * updates on their way and the ones that didn't go live (with ⚠).
 */
export function fixedForYouSummary(fixes: AutomaticFixes): {
    headline: string;
    meta: { text: string; warning?: boolean }[];
} {
    const live = fixes.fixes.filter((f) => f.status === 'deployed').length;
    const services = plural(fixes.services, 'service');
    const meta: { text: string; warning?: boolean }[] = [];
    let headline: string;

    if (live > 0) {
        headline =
            fixes.vulnerabilities > 0
                ? `${plural(fixes.vulnerabilities, 'vulnerability', 'vulnerabilities')} in ${services}`
                : `${plural(live, 'security update')} in ${services}`;
        meta.push({ text: 'In the last 30 days' });

        if (fixes.pending > 0) {
            meta.push({
                text: `${plural(fixes.pending, 'more update')} on the way`,
            });
        }
    } else if (fixes.pending > 0) {
        headline = `${plural(fixes.pending, 'security update')} on the way`;
    } else {
        headline = `${plural(fixes.failed, 'security update')} didn’t go live`;
    }

    if (fixes.failed > 0 && (live > 0 || fixes.pending > 0)) {
        meta.push({ text: `${fixes.failed} didn’t go live`, warning: true });
    }

    return { headline, meta };
}

/**
 * One line per lockfile that still asks for a version an update replaced
 * at build time: "package-lock.json in api still asks for nanoid 3.3.6.
 * Update it next time you work on Shop." Once per lockfile, package and
 * version in a service.
 */
export function lockfileNotes(
    fixes: AutomaticFix[],
): { key: string; lockfile: string; text: string }[] {
    const seen = new Set<string>();
    const notes: { key: string; lockfile: string; text: string }[] = [];

    for (const fix of fixes) {
        if (fix.status !== 'deployed' || !fix.lockfile) {
            continue;
        }

        const key = `${fix.service.id}|${fix.lockfile}|${fix.package}|${fix.fromVersion}`;

        if (seen.has(key)) {
            continue;
        }

        seen.add(key);
        notes.push({
            key,
            lockfile: fix.lockfile,
            text: `in ${fix.service.name} still asks for ${fix.package} ${fix.fromVersion}. Update it next time you work on ${fix.service.projectName}.`,
        });
    }

    return notes;
}
