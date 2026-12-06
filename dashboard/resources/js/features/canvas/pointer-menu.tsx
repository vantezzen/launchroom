import type { ReactNode } from 'react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

/**
 * A menu that opens at a point on screen (the pointer of a right click, or
 * under a focused node for Shift+F10): the dropdown primitive anchored to
 * an invisible 1 px trigger. The canvas' node and pane menus share it, so
 * the ⋯ button and the right click open the same items.
 */
export function PointerMenu({
    position,
    label,
    className = 'w-56',
    onClose,
    children,
}: {
    position: { x: number; y: number };
    /** The menu's accessible name. */
    label: string;
    className?: string;
    onClose: () => void;
    children: ReactNode;
}) {
    return (
        <DropdownMenu open onOpenChange={(open) => !open && onClose()}>
            <DropdownMenuTrigger asChild>
                <span
                    aria-hidden="true"
                    className="pointer-events-none fixed size-px"
                    style={{ left: position.x, top: position.y }}
                />
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className={className}
                aria-label={label}
                // The menu sits where the click was, not under a button.
                onCloseAutoFocus={(event) => event.preventDefault()}
                // A second right click elsewhere moves the menu instead of
                // opening the browser's own on top of the dismissed one.
                onContextMenu={(event) => event.preventDefault()}
            >
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
