import { Fragment } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type CountPart = {
    count: number;
    /** The noun for one ("project"); `many` defaults to one + "s". */
    one: string;
    many?: string;
};

/**
 * A headline sentence whose counts carry the meaning (design-system §13.3):
 * "Found 4 projects with 9 apps, 3 databases and 6 domains." Each count is a
 * quiet chip so the numbers read first; parts with a count of 0 after the
 * first are left out, so the sentence never lists nothing.
 */
export function CountSentence({
    lead,
    parts,
    joiner = 'with',
    trail,
    as: Tag = 'p',
    className,
}: {
    /** Words before the first count: "Found". */
    lead?: ReactNode;
    /** The first part is the subject; the rest follow `joiner`. */
    parts: CountPart[];
    joiner?: string;
    /** Words after the counts, before the full stop: "to import". */
    trail?: ReactNode;
    as?: 'p' | 'h2' | 'h3';
    className?: string;
}) {
    const [subject, ...rest] = parts;
    const others = rest.filter((part) => part.count > 0);

    if (!subject) {
        return null;
    }

    return (
        <Tag className={cn('type-heading text-balance', className)}>
            {lead && <>{lead} </>}
            <Count part={subject} />
            {others.length > 0 && <> {joiner} </>}
            {others.map((part, index) => (
                <Fragment key={part.one}>
                    {index > 0 &&
                        (index === others.length - 1 ? ' and ' : ', ')}
                    <Count part={part} />
                </Fragment>
            ))}
            {trail && <> {trail}</>}.
        </Tag>
    );
}

function Count({ part }: { part: CountPart }) {
    return (
        <span className="whitespace-nowrap">
            <span className="mr-1 inline-flex min-w-[1.6em] items-center justify-center rounded-md bg-hover px-1.5 tabular-nums">
                {part.count.toLocaleString('en')}
            </span>
            {part.count === 1 ? part.one : (part.many ?? `${part.one}s`)}
        </span>
    );
}
