import type { ReactNode } from 'react';
import { StorageImage } from '@/components/storage/storage-image';
import type { DeviceKind } from '@/components/devices/device-image';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import { SpeedMark } from './speed';

/** One place data can go, as a radio card: picture, name, room, speed, and why not. */
export function PlaceOption({
    group,
    value,
    checked,
    onSelect,
    type,
    server,
    title,
    badge,
    detail,
    speed,
    refusal = null,
}: {
    group: string;
    value: string;
    checked: boolean;
    onSelect: () => void;
    type: App.Enums.Storage.StorageType;
    /** The server's picture, for its built-in disk. */
    server?: DeviceKind;
    title: string;
    badge?: string | null;
    detail: ReactNode;
    /** Leave out where speed doesn't apply ("Any server"). */
    speed?: App.Enums.Storage.StorageSpeedRating | null;
    refusal?: string | null;
}) {
    const disabled = refusal !== null;

    return (
        <label
            className={cn(
                'relative flex min-w-0 items-center gap-3 rounded-xl border bg-card py-2.5 pr-4 pl-2 transition-[border-color,box-shadow] duration-fast',
                'has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring has-[:focus-visible]:ring-offset-2 has-[:focus-visible]:ring-offset-background',
                checked
                    ? 'border-foreground shadow-[0_0_0_0.5px_var(--foreground)]'
                    : !disabled && 'hover:border-border-strong',
                disabled ? 'cursor-not-allowed' : 'cursor-pointer',
            )}
        >
            <input
                type="radio"
                name={group}
                value={value}
                checked={checked}
                disabled={disabled}
                onChange={onSelect}
                className="sr-only"
            />
            <StorageImage
                type={type}
                server={server}
                status={disabled ? 'offline' : 'online'}
                size={84}
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="flex min-w-0 flex-wrap items-center gap-x-2">
                    <span
                        className={cn(
                            'truncate type-body font-medium',
                            disabled && 'text-muted-foreground',
                        )}
                    >
                        {title}
                    </span>
                    {badge && !disabled && (
                        <span className="inline-flex h-5 items-center rounded-full bg-hover px-2 type-small text-muted-foreground">
                            {badge}
                        </span>
                    )}
                </span>
                <span className="type-small text-muted-foreground">
                    {refusal ?? detail}
                </span>
                {speed !== undefined && !disabled && (
                    <SpeedMark rating={speed} className="pt-0.5 sm:hidden" />
                )}
            </span>
            {speed !== undefined && !disabled && (
                <SpeedMark
                    rating={speed}
                    className="hidden shrink-0 sm:inline-flex"
                />
            )}
        </label>
    );
}

export function freeText(place: App.Data.Storage.StoragePlaceData): string {
    return place.freeBytes === null
        ? 'Free space not measured yet'
        : `${formatBytes(place.freeBytes)} free`;
}
