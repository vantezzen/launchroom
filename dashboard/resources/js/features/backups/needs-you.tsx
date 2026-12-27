import { Link } from '@inertiajs/react';
import { useContext } from 'react';
import { AttentionSummary } from '@/components/patterns/attention-summary';
import type { AttentionItem } from '@/components/patterns/attention-summary';
import { Button } from '@/components/ui/button';
import { BackupsFixContext } from './action-reason';
import { BackUpButton } from './item-row';
import {
    attentionDetail,
    attentionTone,
    itemTitle,
    needsYou,
} from './overview-model';
import type { BackupItem } from './page-types';

/** The one fix for an item: the blocked action's own fix, What happened, or Back up now. */
function Fix({ item }: { item: BackupItem }) {
    const go = useContext(BackupsFixContext);
    const reason = item.backUp.disabled;

    if (reason?.fixLabel != null && reason.fixHref != null) {
        const href = reason.fixHref;

        return href.startsWith('#') ? (
            <Button size="sm" variant="outline" onClick={() => go(href)}>
                {reason.fixLabel}
            </Button>
        ) : (
            <Button size="sm" variant="outline" asChild>
                <Link href={href}>{reason.fixLabel}</Link>
            </Button>
        );
    }

    if (item.state === 'failed' && item.historyHref !== null) {
        return (
            <Button size="sm" variant="outline" asChild>
                <Link href={item.historyHref}>See what happened</Link>
            </Button>
        );
    }

    return item.backUp.url !== null ? (
        <BackUpButton item={item} alwaysVisible />
    ) : null;
}

/**
 * "Needs attention" on Settings → Backups (U38, D124, design-system §13.3): what
 * needs the reader first, one row each with the project and service they
 * know, the cause as a sentence and its one fix. Healthy items stay below
 * in their (folded) project groups.
 */
export function BackupsNeedsYou({
    items,
    total,
    ok,
}: {
    items: BackupItem[];
    total: number;
    ok: number;
}) {
    const rows: AttentionItem[] = needsYou(items).map((item) => ({
        id: item.id,
        tone: attentionTone(item) ?? 'info',
        title: itemTitle(item),
        detail: attentionDetail(item),
        action: <Fix item={item} />,
    }));

    return (
        <AttentionSummary
            title="Needs attention"
            items={rows}
            limit={5}
            summary={`${ok} of ${total} backed up`}
        />
    );
}
