import { Globe } from 'lucide-react';
import { Fragment } from 'react';
import { DeviceStage } from '@/components/devices/device-stage';
import { Logo } from '@/components/logo';
import { cn } from '@/lib/utils';

/** Above this many, tiles would leave the server's top edge. */
const SHOWN = 4;

/**
 * The project standing on its server before it exists: the internet, the
 * apps and their databases. Decorative, the page says the same in words.
 */
export function ServerPicture({
    apps,
    databases,
    reachable,
    reading = false,
    hasServer,
    className,
}: {
    /** Logo keys. */
    apps: string[];
    databases: string[];
    /** Whether anything gets an address. */
    reachable: boolean;
    reading?: boolean;
    hasServer: boolean;
    className?: string;
}) {
    const many = apps.length + databases.length > 2;
    const shownApps = apps.slice(0, SHOWN - Math.min(databases.length, 1));
    const shownDatabases = databases.slice(0, SHOWN - shownApps.length);
    const line = <span className="mb-5 h-[1.5px] w-5 shrink-0 bg-faint" />;
    const lift = 'shadow-[0_6px_12px_-4px_rgb(0_0_0/0.35)]';

    return (
        <div aria-hidden="true">
            <DeviceStage
                device="cloud"
                status={hasServer ? 'online' : 'pending'}
                dimmed={!hasServer}
                size={300}
                className={cn(
                    'h-[214px] overflow-hidden bg-[radial-gradient(var(--border-strong)_1px,transparent_1.2px)] [background-size:12px_12px]',
                    className,
                )}
            >
                <span className="flex items-end">
                    {reachable && apps.length < 3 && (
                        <>
                            <span
                                className={cn(
                                    'mb-1.5 flex size-7 items-center justify-center rounded-full border bg-card',
                                    lift,
                                )}
                            >
                                <Globe className="size-3.5" />
                            </span>
                            {line}
                        </>
                    )}
                    {shownApps.map((logo, index) => (
                        <Logo
                            key={index}
                            kind={logo}
                            size={many ? 44 : 56}
                            decorative
                            className={cn(
                                reading
                                    ? 'border-dashed border-faint text-faint'
                                    : lift,
                                index > 0 && 'ml-2.5',
                            )}
                        />
                    ))}
                    {shownDatabases.map((logo, index) => (
                        <Fragment key={logo}>
                            {index === 0 && line}
                            <Logo
                                kind={logo}
                                size={44}
                                decorative
                                className={cn(lift, index > 0 && 'ml-2.5')}
                            />
                        </Fragment>
                    ))}
                </span>
            </DeviceStage>
        </div>
    );
}
