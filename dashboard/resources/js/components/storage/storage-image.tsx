import { DeviceImage, RenderImage } from '@/components/devices/device-image';
import type {
    DeviceKind,
    DeviceStatus,
} from '@/components/devices/device-image';
import { cn } from '@/lib/utils';

/**
 * The picture of a storage (D170), on the device renders' 320 × 200 canvas
 * with their baseline, camera and contact shadow, so it stands next to a
 * server without a jump: a disk is the hard drive render, a network
 * storage the NAS, a server's built-in disk the server. `outline` is a disk
 * nobody uses yet: the drive as a dashed ghost.
 */
export function StorageImage({
    type,
    status = 'online',
    size = 168,
    server = 'unknown',
    outline = false,
    className,
}: {
    type: App.Enums.Storage.StorageType;
    status?: DeviceStatus;
    size?: number;
    /** What the server is, for its built-in disk. */
    server?: DeviceKind;
    outline?: boolean;
    className?: string;
}) {
    if (type === 'own') {
        return (
            <DeviceImage
                device={server}
                status={status}
                size={size}
                className={className}
            />
        );
    }

    if (type === 'network') {
        return (
            <DeviceImage
                device="nas"
                status={outline ? 'pending' : status}
                size={size}
                className={cn(outline && 'grayscale', className)}
            />
        );
    }

    if (outline) {
        return <DriveOutline size={size} className={className} />;
    }

    return (
        <RenderImage
            render="disk"
            status={status}
            size={size}
            className={className}
        />
    );
}

/** The contour of the drive render, at its place on the canvas. */
function DriveOutline({
    size,
    className,
}: {
    size: number;
    className?: string;
}) {
    return (
        <svg
            viewBox="0 0 320 200"
            width={size}
            height={(size * 200) / 320}
            aria-hidden="true"
            className={cn('shrink-0 text-border-strong', className)}
            fill="none"
            stroke="currentColor"
            strokeWidth={Math.max(1.5, 220 / size)}
            strokeDasharray="6 5"
            strokeLinejoin="round"
        >
            <path d="M77.1 130.2 98.6 70.6H221.7L242.9 130.2" />
            <rect x="75.5" y="131.3" width="169.0" height="30.5" rx="3" />
        </svg>
    );
}
