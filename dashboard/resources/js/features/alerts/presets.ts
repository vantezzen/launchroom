/**
 * Notification presets (U40, D124, docs/15 §3.6): the 18 rules as three
 * choices. Recommended is every rule's default; Only critical keeps the
 * rules that are critical by default (a deploy fails, a service is down, a
 * server goes offline, a backup fails, a server stops serving your
 * domains) at their default thresholds; anything else is Custom. Pure, so
 * it is tested without React.
 */

export type RuleRow = {
    rule: App.Enums.Alerts.AlertRule;
    enabled: boolean;
    threshold: number | null;
    duration: number | null;
};

export type Preset = 'recommended' | 'critical' | 'custom';

type Rule = Pick<
    App.Data.Alerts.AlertRuleData,
    'rule' | 'recommended' | 'critical' | 'thresholdDefault' | 'durationDefault'
>;

export const PRESETS: { value: Preset; label: string; description: string }[] =
    [
        {
            value: 'recommended',
            label: 'Recommended',
            description:
                'Failures, outages, full disks, expiring certificates and security updates.',
        },
        {
            value: 'critical',
            label: 'Only critical',
            description:
                'Only when something is down or failed: deploys, services, servers, backups.',
        },
        {
            value: 'custom',
            label: 'Custom',
            description: 'Pick each alert and its threshold yourself.',
        },
    ];

function wanted(rule: Rule, preset: Exclude<Preset, 'custom'>): boolean {
    return preset === 'recommended' ? rule.recommended : rule.critical;
}

/** The rows a preset sets, in the order of `rules`. */
export function rowsFor(
    rules: Rule[],
    preset: Exclude<Preset, 'custom'>,
): RuleRow[] {
    return rules.map((rule) => ({
        rule: rule.rule,
        enabled: wanted(rule, preset),
        threshold: rule.thresholdDefault,
        duration: rule.durationDefault,
    }));
}

/** Which preset the rows match, or custom. */
export function presetOf(rules: Rule[], rows: RuleRow[]): Preset {
    const matches = (preset: Exclude<Preset, 'custom'>) =>
        rules.every((rule, index) => {
            const row = rows[index];

            return (
                row !== undefined &&
                row.enabled === wanted(rule, preset) &&
                row.threshold === rule.thresholdDefault &&
                row.duration === rule.durationDefault
            );
        });

    if (matches('recommended')) {
        return 'recommended';
    }

    return matches('critical') ? 'critical' : 'custom';
}

/** "Above 90 % for 10 min", "More than 90 % full", "Less than 14 days left"; null without a threshold. */
export function thresholdSentence(
    rule: Pick<App.Data.Alerts.AlertRuleData, 'rule' | 'thresholdUnit'>,
    row: Pick<RuleRow, 'threshold' | 'duration'>,
): string | null {
    if (rule.thresholdUnit === null || row.threshold === null) {
        return null;
    }

    if (rule.thresholdUnit === 'days') {
        return `Less than ${row.threshold} days left`;
    }

    if (rule.rule === 'disk_full') {
        return `More than ${row.threshold} % full`;
    }

    return row.duration !== null
        ? `Above ${row.threshold} % for ${row.duration} min`
        : `Above ${row.threshold} %`;
}

/** "13 of 18 on". */
export function enabledSummary(rows: RuleRow[]): string {
    const on = rows.filter((row) => row.enabled).length;

    return `${on} of ${rows.length} on`;
}
