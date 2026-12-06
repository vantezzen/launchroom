import { LayoutGrid, Maximize } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Logo } from '@/components/logo';
import {
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { choices } from '@/features/add-service/add-service-sheet';
import type { AddChoice } from '@/features/add-service/store';
import { PointerMenu } from './pointer-menu';

/** A toolbar icon in the 20 px column the logos above use. */
function ViewIcon({ icon: Icon }: { icon: LucideIcon }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-5 shrink-0 items-center justify-center"
        >
            <Icon />
        </span>
    );
}

/**
 * Right click on the empty canvas: the Add sheet's own choices (picking one
 * opens the sheet on it, the new service placed where the click was), then
 * Fit and Tidy from the toolbar. Without `onAdd` (no permission to change
 * the environment) only the view items are left.
 */
export function CanvasContextMenu({
    position,
    onAdd,
    onFit,
    onTidy,
    onClose,
}: {
    position: { x: number; y: number };
    onAdd?: (choice: AddChoice) => void;
    onFit: () => void;
    onTidy?: () => void;
    onClose: () => void;
}) {
    return (
        <PointerMenu position={position} label="Canvas" onClose={onClose}>
            {onAdd && (
                <>
                    <DropdownMenuLabel className="type-small text-muted-foreground">
                        Add a service
                    </DropdownMenuLabel>
                    {choices.map((choice) => (
                        <DropdownMenuItem
                            key={choice.id}
                            onSelect={() => onAdd(choice.id)}
                        >
                            <Logo kind={choice.logo} size={20} decorative />
                            {choice.title}
                        </DropdownMenuItem>
                    ))}
                    <DropdownMenuSeparator />
                </>
            )}
            <DropdownMenuItem onSelect={onFit}>
                <ViewIcon icon={Maximize} />
                Fit to screen
            </DropdownMenuItem>
            {onTidy && (
                <DropdownMenuItem onSelect={onTidy}>
                    <ViewIcon icon={LayoutGrid} />
                    Tidy up layout
                </DropdownMenuItem>
            )}
        </PointerMenu>
    );
}
