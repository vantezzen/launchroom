import type { StepStatus } from '@/components/steps/step-icon';
import type { StatusState } from '@/components/status';
import { labelOf, vocabulary } from '@/lib/vocabulary';

type Item = App.Data.Imports.Pages.ImportRunItemData;
type ItemStatus = App.Enums.Imports.ImportItemStatus;
type Step = App.Enums.Imports.ImportItemStep;

const STATE: Record<ItemStatus, StatusState> = {
    pending: 'idle',
    running: 'progress',
    waiting: 'warning',
    done: 'active',
    failed: 'failed',
    skipped: 'idle',
    cancelled: 'idle',
};

/** An item's status as `Status` props: the word from the enum, the cue from its state. */
export function itemStatus(item: Pick<Item, 'status'>): {
    state: StatusState;
    label: string;
} {
    return {
        state: STATE[item.status],
        label:
            labelOf(vocabulary.Imports.ImportItemStatus, item.status) ??
            item.status,
    };
}

export function stepLabel(step: Step): string {
    return labelOf(vocabulary.Imports.ImportItemStep, step) ?? step;
}

const FAILED: Partial<Record<Step, string>> = {
    create: 'The project couldn’t be created',
    prepare: 'The database didn’t start',
    wait_for_data: 'The data didn’t arrive',
    deploy: 'The deploy failed',
    health: 'The app didn’t answer its health check',
    reach: 'launchroom couldn’t reach the database',
    copy: 'The copy stopped',
    verify: 'Tables are missing after the copy',
    upload: 'The files didn’t arrive',
    fill: 'Copying the files stopped',
    dns: 'The domain couldn’t be added',
};

/** What went wrong at a step, in plain words: "The copy stopped". */
export function failedHeadline(step: Step | null): string {
    return (step && FAILED[step]) ?? 'This step failed';
}

/**
 * Each of an item's steps as a `StepList` status: the ones before its
 * current step are done, the current one carries the item's status, the
 * rest wait. A skipped item skips what it didn't reach.
 */
export function stepStatuses(item: Item): { step: Step; status: StepStatus }[] {
    const current = item.steps.indexOf(item.failedStep ?? item.step);

    return item.steps.map((step, index) => {
        if (item.status === 'done' || index < current) {
            return { step, status: 'succeeded' };
        }

        if (index > current) {
            return {
                step,
                status:
                    item.status === 'skipped' || item.status === 'cancelled'
                        ? 'skipped'
                        : 'pending',
            };
        }

        const status: Record<ItemStatus, StepStatus> = {
            pending: 'pending',
            running: 'running',
            waiting: 'pending',
            done: 'succeeded',
            failed: 'failed',
            skipped: 'skipped',
            cancelled: 'canceled',
        };

        return { step, status: status[item.status] };
    });
}

/** Terminal steps ("Ready", "Copied", "Serves traffic") read as the outcome, not a step to show. */
export function visibleSteps(item: Item) {
    return stepStatuses(item).filter(
        ({ step }) => !vocabulary.Imports.ImportItemStep[step].isTerminal,
    );
}
