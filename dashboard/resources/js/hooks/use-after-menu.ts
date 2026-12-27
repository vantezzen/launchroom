import { useRef } from 'react';

/**
 * Opens something from a menu item once the menu has closed. While a menu
 * closes it still takes the focus back, and a popover opened meanwhile
 * loses the focus and closes at once. Call `ask` in the item's `onSelect`
 * and pass `onCloseAutoFocus` to the menu's content.
 */
export function useAfterMenu<T>(open: (value: T) => void) {
    const asked = useRef<{ value: T } | null>(null);

    return {
        ask: (value: T) => {
            asked.current = { value };
        },
        onCloseAutoFocus: (event: Event) => {
            const waiting = asked.current;

            if (waiting) {
                asked.current = null;
                // What opens takes the focus, not the menu's trigger.
                event.preventDefault();
                open(waiting.value);
            }
        },
    };
}
