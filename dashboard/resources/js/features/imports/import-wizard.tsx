import type { ReactNode } from 'react';
import { PageHeader } from '@/components/patterns/page';
import { Wizard } from '@/components/patterns/wizard';
import { SourceLogo } from './source-picker';
import { sourceLabel } from './sources';
import type { SourceKind } from './sources';

export type ImportStep = 'source' | 'connect' | 'read' | 'choose' | 'review';

const STEPS: { id: ImportStep; title: string }[] = [
    { id: 'source', title: 'Source' },
    { id: 'connect', title: 'Connect' },
    { id: 'read', title: 'Read' },
    { id: 'choose', title: 'Choose' },
    { id: 'review', title: 'Review' },
];

/**
 * The import's guided steps across its pages (new, discover, plan): one
 * step header from Source to Review, earlier steps as one-line summaries,
 * the open step in the card. The URL carries the step (`?source=`,
 * `?step=`), so Back and reload land on the same step.
 */
export function ImportWizard({
    step,
    source,
    summaries = {},
    onStepSelect,
    footer,
    children,
}: {
    step: ImportStep;
    source?: SourceKind | null;
    /** One line per done step: "Railway", "Connected as acme". */
    summaries?: Partial<Record<ImportStep, ReactNode>>;
    onStepSelect?: (step: ImportStep) => void;
    footer?: ReactNode;
    children: ReactNode;
}) {
    const current = STEPS.findIndex((entry) => entry.id === step);

    return (
        <>
            <PageHeader
                title={
                    source
                        ? `Import from ${sourceLabel(source)}`
                        : 'Import from another platform'
                }
                media={
                    source ? <SourceLogo kind={source} size={44} /> : undefined
                }
            />
            <Wizard
                steps={STEPS.map((entry) => ({
                    ...entry,
                    summary: summaries[entry.id],
                }))}
                current={current}
                onStepSelect={
                    onStepSelect
                        ? (index) => onStepSelect(STEPS[index].id)
                        : undefined
                }
                footer={footer}
            >
                {children}
            </Wizard>
        </>
    );
}
