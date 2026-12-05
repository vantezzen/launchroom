import { useForm } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Fragment, useState } from 'react';
import InputError from '@/components/input-error';
import { OptionCards } from '@/components/patterns/option-cards';
import { Section } from '@/components/patterns/section';
import { UnsavedBar } from '@/components/patterns/unsaved-bar';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { TimeAgo } from '@/components/time-ago';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { update } from '@/routes/notifications/rules';
import {
    enabledSummary,
    PRESETS,
    presetOf,
    rowsFor,
    thresholdSentence,
} from './presets';
import type { Preset, RuleRow } from './presets';

type Rule = App.Data.Alerts.AlertRuleData;

const GROUPS: { key: string; label: string }[] = [
    { key: 'services', label: 'Services' },
    { key: 'servers', label: 'Servers' },
    { key: 'data', label: 'Domains and backups' },
    { key: 'security', label: 'Security' },
];

function NumberField({
    id,
    value,
    min,
    max,
    label,
    disabled,
    onChange,
}: {
    id: string;
    value: number | null;
    min: number;
    max: number;
    label: string;
    disabled: boolean;
    onChange: (value: number | null) => void;
}) {
    return (
        <Input
            id={id}
            type="number"
            inputMode="numeric"
            min={min}
            max={max}
            aria-label={label}
            disabled={disabled}
            className="h-8 w-16 px-2 text-center tabular-nums"
            value={value ?? ''}
            onChange={(event) =>
                onChange(
                    event.target.value === ''
                        ? null
                        : Number(event.target.value),
                )
            }
        />
    );
}

/** "Above [90] % for [10] min": the threshold's fields inside its sentence. */
function ThresholdFields({
    rule,
    row,
    disabled,
    onChange,
}: {
    rule: Rule;
    row: RuleRow;
    disabled: boolean;
    onChange: (patch: Partial<RuleRow>) => void;
}) {
    const threshold = (
        <NumberField
            id={`${rule.rule}-threshold`}
            value={row.threshold}
            min={rule.thresholdMin ?? 0}
            max={rule.thresholdMax ?? 100}
            label={`${rule.label}: threshold`}
            disabled={disabled}
            onChange={(value) => onChange({ threshold: value })}
        />
    );

    return (
        <span className="flex flex-wrap items-center gap-1.5 type-body text-muted-foreground">
            {rule.thresholdUnit === 'days' ? (
                <>Less than {threshold} days left</>
            ) : rule.rule === 'disk_full' ? (
                <>More than {threshold} % full</>
            ) : (
                <>
                    Above {threshold} %
                    {rule.duration !== null && (
                        <>
                            {' '}
                            for
                            <NumberField
                                id={`${rule.rule}-duration`}
                                value={row.duration}
                                min={rule.durationMin ?? 1}
                                max={rule.durationMax ?? 30}
                                label={`${rule.label}: minutes`}
                                disabled={disabled}
                                onChange={(value) =>
                                    onChange({ duration: value })
                                }
                            />
                            min
                        </>
                    )}
                </>
            )}
        </span>
    );
}

/**
 * One rule: switch, label, one line, and the threshold as a sentence with
 * **Adjust** to change it (the fields stay closed until asked for).
 */
function RuleRowView({
    rule,
    row,
    canManage,
    error,
    onChange,
}: {
    rule: Rule;
    row: RuleRow;
    canManage: boolean;
    error?: string;
    onChange: (patch: Partial<RuleRow>) => void;
}) {
    const [adjusting, setAdjusting] = useState(false);
    const sentence = thresholdSentence(rule, row);

    return (
        <SettingsRow
            label={
                <span className="inline-flex flex-wrap items-center gap-2">
                    {rule.label}
                    {rule.forInstanceOwner && (
                        <Badge variant="outline" className="font-normal">
                            For the instance owner
                        </Badge>
                    )}
                </span>
            }
            htmlFor={`${rule.rule}-enabled`}
            description={
                <span className="flex flex-col gap-1.5">
                    <span>{rule.description}</span>
                    {row.enabled &&
                        sentence !== null &&
                        (adjusting ? (
                            <ThresholdFields
                                rule={rule}
                                row={row}
                                disabled={!canManage}
                                onChange={onChange}
                            />
                        ) : (
                            <span className="flex flex-wrap items-center gap-x-2 type-body text-foreground">
                                {sentence}
                                {canManage && (
                                    <button
                                        type="button"
                                        onClick={() => setAdjusting(true)}
                                        className="rounded-sm type-small font-medium text-signal underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        Adjust
                                    </button>
                                )}
                            </span>
                        ))}
                    <span className="type-small text-muted-foreground">
                        {rule.lastFiredAt ? (
                            <>
                                Last alert <TimeAgo value={rule.lastFiredAt} />
                                {rule.lastFiredTitle &&
                                    `: ${rule.lastFiredTitle}`}
                            </>
                        ) : (
                            'No alerts yet'
                        )}
                    </span>
                    <InputError message={error} />
                </span>
            }
            align="start"
            inline
        >
            <Switch
                id={`${rule.rule}-enabled`}
                checked={row.enabled}
                disabled={!canManage}
                onCheckedChange={(enabled) => onChange({ enabled })}
            />
        </SettingsRow>
    );
}

/**
 * "What we tell you about" (U40, docs/15 §3.4, §3.6): three presets on top
 * (Recommended, Only critical, Custom); the 18 rules sit behind "Show each
 * alert", open by themselves for Custom. Thresholds read as sentences with
 * Adjust. Changes collect in the floating unsaved bar.
 */
export function RulesCard({
    rules,
    canManage,
}: {
    rules: Rule[];
    canManage: boolean;
}) {
    const initial = rules.map((rule): RuleRow => ({
        rule: rule.rule,
        enabled: rule.enabled,
        threshold: rule.threshold,
        duration: rule.duration,
    }));
    const form = useForm<{ rules: RuleRow[] }>({ rules: initial });
    const errors = form.errors as Record<string, string | undefined>;
    const current = presetOf(rules, form.data.rules);
    const [open, setOpen] = useState(current === 'custom');
    // "Custom" stays picked while the rows still match a preset.
    const [customPicked, setCustomPicked] = useState(false);
    const hasErrors = Object.keys(errors).length > 0;
    const expanded = open || hasErrors;

    const change = (index: number, patch: Partial<RuleRow>) =>
        form.setData(
            'rules',
            form.data.rules.map((row, i) =>
                i === index ? { ...row, ...patch } : row,
            ),
        );

    const choose = (preset: Preset) => {
        if (preset === 'custom') {
            setCustomPicked(true);
            setOpen(true);

            return;
        }

        setCustomPicked(false);
        form.setData('rules', rowsFor(rules, preset));
    };

    return (
        <Section
            title="What we tell you about"
            description="One message when an alert starts and one when it’s resolved."
        >
            <OptionCards<Preset>
                label="Which alerts"
                value={customPicked ? 'custom' : current}
                onChange={canManage ? choose : () => undefined}
                options={PRESETS.map((preset) => ({
                    value: preset.value,
                    title: preset.label,
                    description: preset.description,
                    disabled: !canManage,
                }))}
            />

            <SettingsCard>
                <button
                    type="button"
                    aria-expanded={expanded}
                    onClick={() => setOpen((value) => !value)}
                    className="flex min-h-12 w-full items-center gap-2 px-5 py-3 text-left transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none"
                >
                    <ChevronRight
                        aria-hidden="true"
                        className={cn(
                            'size-4 shrink-0 text-muted-foreground transition-transform duration-fast',
                            expanded && 'rotate-90',
                        )}
                    />
                    <span className="flex-1 type-label">Each alert</span>
                    <span className="type-small text-muted-foreground tabular-nums">
                        {enabledSummary(form.data.rules)}
                    </span>
                </button>
                {expanded &&
                    GROUPS.map((group) => (
                        <Fragment key={group.key}>
                            <div className="bg-recessed px-5 py-2 type-label text-muted-foreground">
                                {group.label}
                            </div>
                            {rules.map((rule, index) =>
                                rule.group !== group.key ? null : (
                                    <RuleRowView
                                        key={rule.rule}
                                        rule={rule}
                                        row={form.data.rules[index]}
                                        canManage={canManage}
                                        error={
                                            errors[
                                                `rules.${index}.threshold`
                                            ] ??
                                            errors[`rules.${index}.duration`]
                                        }
                                        onChange={(patch) =>
                                            change(index, patch)
                                        }
                                    />
                                ),
                            )}
                        </Fragment>
                    ))}
                {expanded && canManage && current !== 'recommended' && (
                    <div className="flex justify-end px-5 py-3">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => choose('recommended')}
                        >
                            Back to recommended
                        </Button>
                    </div>
                )}
            </SettingsCard>

            <UnsavedBar
                open={form.isDirty}
                saving={form.processing}
                onReset={() => form.reset()}
                onSave={() =>
                    form.put(update().url, {
                        preserveScroll: true,
                        onSuccess: () => form.setDefaults(),
                    })
                }
            />
        </Section>
    );
}
