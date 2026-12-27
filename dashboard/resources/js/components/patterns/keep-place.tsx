import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';

/**
 * For something that arrives after the page and has more of the page below
 * it. When the pointer is on what follows, or this is above the visible
 * part, the page scrolls by the added height, so nothing moves under the
 * mouse.
 */
export function KeepPlace({ children }: { children: ReactNode }) {
    const ref = useRef<HTMLDivElement>(null);
    const pointer = useRef<number | null>(null);

    useEffect(() => {
        const box = ref.current;

        if (!box) {
            return;
        }

        const track = (event: PointerEvent) => {
            pointer.current =
                event.pointerType === 'mouse' ? event.clientY : null;
        };
        const leave = () => {
            pointer.current = null;
        };
        let height = box.offsetHeight;
        // Runs after layout and before paint: the jump is never drawn.
        const observer = new ResizeObserver(() => {
            // An empty box takes no space, not even its parent's gap.
            const gap =
                parseFloat(getComputedStyle(box.parentElement ?? box).rowGap) ||
                0;
            const added = box.offsetHeight + gap;
            const top = box.getBoundingClientRect().top;

            if (
                height === 0 &&
                box.offsetHeight > 0 &&
                (top < 0 || (pointer.current !== null && pointer.current > top))
            ) {
                window.scrollBy({ top: added, behavior: 'instant' });
            }

            height = box.offsetHeight;
        });

        observer.observe(box);
        window.addEventListener('pointermove', track, { passive: true });
        document.addEventListener('pointerleave', leave);

        return () => {
            observer.disconnect();
            window.removeEventListener('pointermove', track);
            document.removeEventListener('pointerleave', leave);
        };
    }, []);

    // The browser's own correction would add to this one.
    return (
        <div ref={ref} className="[overflow-anchor:none] empty:hidden">
            {children}
        </div>
    );
}
