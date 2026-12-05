type Find = Pick<App.Data.Traces.TraceFindData, 'from' | 'to' | 'around'>;

const clock = new Intl.DateTimeFormat(undefined, {
    hour: '2-digit',
    minute: '2-digit',
});

/**
 * When the search looked, as words after "Logs" or a sentence: "around
 * 14:05" for a given time (the middle of the window), "in the last hour"
 * without one.
 */
export function aroundWords(find: Find): string {
    if (!find.around) {
        return 'in the last hour';
    }

    const middle = (Date.parse(find.from) + Date.parse(find.to)) / 2;

    return `around ${clock.format(new Date(middle))}`;
}

/** An ISO time as a `datetime-local` value in the viewer's time zone. */
export function localInputValue(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const pad = (n: number) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}
