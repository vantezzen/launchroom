import { useEffect, useState } from 'react';

/** `value` once it hasn't changed for a moment, for lookups while typing. */
export function useSettled<T>(value: T, ms = 600): T {
    const [settled, setSettled] = useState(value);

    useEffect(() => {
        const timer = window.setTimeout(() => setSettled(value), ms);

        return () => window.clearTimeout(timer);
    }, [value, ms]);

    return settled;
}
