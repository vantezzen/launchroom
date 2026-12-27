import { ArrowRight, Check, Database, FolderClosed, Globe, HardDrive, Lock, Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { Device } from '@/components/marketing/device';
import { Moment } from '@/components/marketing/moments';
import { cn } from '@/lib/cn';

/*
 * The compositions of /features/storage: device renders with rebuilt pieces
 * of the dashboard. The animated ones play once (app/global.css, `.lr-b-*`
 * and `.lr-m-*`); their markup is the end state.
 */

/* ---- Pieces ------------------------------------------------------------ */

const pictures = [
    {
        name: 'lamp.jpg',
        from: '#f6e3c5',
        to: '#e9c794',
        shape: (
            <>
                <path d="M46 26h28l10 24H36z" fill="#fff8ec" />
                <path d="M36 50h48" stroke="#d9ab69" strokeWidth="2" />
                <path d="M60 50v26" stroke="#5b4630" strokeWidth="3.500" />
                <rect x="46" y="75" width="28" height="4.500" rx="2.200" fill="#5b4630" />
            </>
        ),
    },
    {
        name: 'mug.jpg',
        from: '#d5e3ea',
        to: '#a9c4d1',
        shape: (
            <>
                <path d="M78 42h7a10 10 0 0 1 0 20h-7" fill="none" stroke="#33566a" strokeWidth="5" />
                <path d="M40 34h39v34a11 11 0 0 1-11 11H51a11 11 0 0 1-11-11z" fill="#3f6a82" />
                <ellipse cx="59.500" cy="34" rx="19.500" ry="4.500" fill="#2a4757" />
            </>
        ),
    },
    {
        name: 'vase.jpg',
        from: '#eedbd5',
        to: '#d9b2a6',
        shape: (
            <>
                <path
                    d="M60 44C58 30 50 24 44 21M60 44c0-16 3-22 5-28M61 44c4-12 11-15 18-17"
                    fill="none"
                    stroke="#5d6b4c"
                    strokeWidth="2"
                />
                <circle cx="43" cy="20" r="4.500" fill="#c4553d" />
                <circle cx="65" cy="15" r="4.500" fill="#d8745c" />
                <circle cx="80" cy="26" r="4.500" fill="#c4553d" />
                <path d="M53 42h14c0 9 11 12 11 24 0 8-6 13-18 13s-18-5-18-13c0-12 11-15 11-24z" fill="#fbf4f0" />
            </>
        ),
    },
    {
        name: 'chair.jpg',
        from: '#dfe5d6',
        to: '#b9c6a6',
        shape: (
            <>
                <path d="M44 52 39 80M76 52l5 28M50 54l-1 22M70 54l1 22" stroke="#7a5a3a" strokeWidth="3" />
                <path d="M43 20h34q4 0 3.500 4L77 46H43l-3.500-22q-.500-4 3.500-4z" fill="#55704a" />
                <rect x="39" y="45" width="42" height="9" rx="4.500" fill="#435a3a" />
            </>
        ),
    },
    {
        name: 'clock.jpg',
        from: '#e2dfec',
        to: '#bdb6d3',
        shape: (
            <>
                <circle cx="60" cy="48" r="29" fill="#4c4468" />
                <circle cx="60" cy="48" r="24" fill="#faf9fd" />
                <path d="M60 33v15l10 7" fill="none" stroke="#4c4468" strokeWidth="3" strokeLinecap="round" />
            </>
        ),
    },
    {
        name: 'plant.jpg',
        from: '#e9e6df',
        to: '#cfc8b8',
        shape: (
            <>
                <path
                    d="M60 56C44 52 36 40 38 26c14 2 22 12 22 30zM60 56c0-22 8-34 24-38 2 18-6 32-24 38z"
                    fill="#5f8455"
                />
                <path d="M60 58c-3-16-1-28 2-40 8 12 8 26-2 40z" fill="#7ba06e" />
                <path d="M46 56h28l-4 24H50z" fill="#b8683f" />
            </>
        ),
    },
];

function Picture({ index, className }: { index: number; className?: string }) {
    const p = pictures[index];
    return (
        <svg
            viewBox="0 0 120 96"
            preserveAspectRatio="xMidYMid slice"
            aria-hidden="true"
            className={cn('block w-full rounded-[8px]', className)}
        >
            <defs>
                <linearGradient id={`lr-pic-${index}`} x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" stopColor={p.from} />
                    <stop offset="1" stopColor={p.to} />
                </linearGradient>
            </defs>
            <rect width="120" height="96" fill={`url(#lr-pic-${index})`} />
            <ellipse cx="60" cy="81" rx="30" ry="4" fill="#000" opacity=".1" />
            {p.shape}
        </svg>
    );
}

function Tile({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <span
            className={cn(
                'flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border bg-card text-foreground [&_svg]:size-[18px]',
                className,
            )}
        >
            {children}
        </span>
    );
}

function Dot() {
    return <span className="size-2 shrink-0 rounded-full bg-status-ok" />;
}

/** `before` is where the fill starts when a moment animates it. */
function Bar({
    used,
    before = used,
    className,
    fill,
}: {
    used: number;
    before?: number;
    className?: string;
    fill?: string;
}) {
    return (
        <span className={cn('block h-1.5 w-full overflow-hidden rounded-full bg-border-strong', className)}>
            <span
                className={cn('block h-full rounded-full bg-foreground', fill)}
                style={
                    {
                        transform: `translateX(${used - 100}%)`,
                        '--lr-before': `translateX(${before - 100}%)`,
                    } as React.CSSProperties
                }
            />
        </span>
    );
}

function DataCard({
    icon,
    name,
    kind,
    size,
    children,
    className,
}: {
    icon: ReactNode;
    name: string;
    kind: string;
    size: string;
    children?: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('w-full rounded-card border border-border bg-card p-3.5 text-left shadow-float', className)}>
            <div className="flex items-center gap-3">
                <Tile>{icon}</Tile>
                <span className="flex min-w-0 flex-1 flex-col">
                    <span className="truncate text-[14px] leading-5 font-semibold">{name}</span>
                    <span className="truncate type-small text-muted-foreground">{kind}</span>
                </span>
                <span className={cn('text-[13px] tabular-nums', !children && 'max-sm:hidden')}>{size}</span>
            </div>
            {children}
        </div>
    );
}

/* ---- Hero -------------------------------------------------------------- */

function Place({ name, kind, free, used }: { name: string; kind: string; free: string; used: number }) {
    return (
        <div className="flex w-full max-w-[230px] flex-col gap-2">
            <div className="flex flex-col items-center text-center">
                <span className="text-[15px] font-semibold">{name}</span>
                <span className="type-small text-muted-foreground">{kind}</span>
            </div>
            <Bar used={used} />
            <span className="text-center type-small text-muted-foreground tabular-nums">{free}</span>
        </div>
    );
}

/* The drive render is smaller than the others: it is scaled from the shared
 * baseline (81% of the canvas), so it stays level with them. */

/** One server with a built-in disk, an attached disk and a NAS, and what each of them holds. */
export function StorageStage() {
    return (
        <div
            role="img"
            aria-label="Three places for data: the built-in disk of a server holds the Bucket uploads, an attached disk holds the database orders-db, and a NAS holds the files of Nextcloud."
            className="overflow-hidden rounded-[24px] border border-border bg-gradient-to-b from-background to-recessed shadow-float"
        >
            <div
                aria-hidden="true"
                className="grid grid-cols-2 items-end gap-x-4 gap-y-12 px-4 pt-8 pb-10 sm:px-8 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)_minmax(0,1fr)] lg:gap-x-10 lg:px-14 lg:pt-16 lg:pb-14"
            >
                <div className="order-2 flex flex-col items-center lg:order-1">
                    <DataCard
                        icon={<FolderClosed />}
                        name="nextcloud"
                        kind="Files"
                        size="212 GB"
                        className="max-sm:[&_[class*=size-9]]:hidden"
                    />
                    <Device render="nas" width={340} fluid sizes="340px" className="-mt-1 lg:-mt-2" />
                    <Place name="nas" kind="Network storage" free="2.6 TB free" used={34} />
                </div>
                <div className="order-1 col-span-2 flex flex-col items-center lg:order-2 lg:col-span-1">
                    <DataCard
                        icon={<HardDrive />}
                        name="uploads"
                        kind="Bucket"
                        size="18 GB"
                        className="max-w-[400px] p-4"
                    >
                        <div className="mt-3.5 grid grid-cols-3 gap-2">
                            {pictures.map((p, i) => (
                                <Picture key={p.name} index={i} />
                            ))}
                        </div>
                    </DataCard>
                    <Device render="server" width={460} fluid sizes="460px" className="-mt-20 sm:-mt-24 lg:-mt-28" />
                    <Place name="web-2" kind="Built-in disk" free="47 GB free" used={41} />
                </div>
                <div className="order-3 flex flex-col items-center">
                    <DataCard
                        icon={<Database />}
                        name="orders-db"
                        kind="PostgreSQL"
                        size="118 GB"
                        className="max-sm:[&_[class*=size-9]]:hidden"
                    />
                    <Device
                        render="disk"
                        width={340}
                        fluid
                        sizes="390px"
                        className="-mt-1 origin-[50%_81%] scale-[1.15] lg:-mt-2"
                    />
                    <Place name="data-disk" kind="Attached disk" free="317 GB free" used={37} />
                </div>
            </div>
        </div>
    );
}

/* ---- Buckets ----------------------------------------------------------- */

/** A Bucket lands on the canvas, the app gets its keys, and uploaded pictures appear in it. */
export function BucketMoment({ className }: { className?: string }) {
    return (
        <Moment
            className={cn(
                'relative overflow-hidden rounded-[24px] border border-border bg-background shadow-float',
                className,
            )}
            label="On the canvas, a Bucket is added next to a shop app. A connection draws itself between them, the app shows Connected to uploads, and uploaded pictures appear in the Bucket."
        >
            <div className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px]" />
            <div className="relative grid items-center p-5 sm:p-10 md:grid-cols-[minmax(0,5fr)_minmax(90px,2.4fr)_minmax(0,8fr)] lg:p-14">
                <div className="rounded-card border border-border bg-card p-4 shadow-card">
                    <div className="flex items-center gap-3">
                        <Tile>
                            <Globe />
                        </Tile>
                        <span className="flex min-w-0 flex-col">
                            <span className="text-[14px] leading-5 font-semibold">shop</span>
                            <span className="truncate type-small text-muted-foreground">acme/storefront</span>
                        </span>
                    </div>
                    <div className="mt-3 flex flex-col gap-1.5 type-small">
                        <span className="flex items-center gap-1.5">
                            <Dot />
                            Live
                        </span>
                        <span className="lr-b-connected flex items-center gap-1.5 text-status-ok">
                            <Check className="size-3.5" strokeWidth={2.5} />
                            Connected to uploads
                        </span>
                    </div>
                </div>
                <div className="relative flex h-16 items-center justify-center md:h-full">
                    <span className="absolute inset-0 flex items-center justify-center">
                        <span className="lr-b-line block h-full w-[1.5px] bg-foreground/35 md:h-[1.5px] md:w-full" />
                    </span>
                    <span className="lr-b-pill relative rounded-full border border-border-strong bg-card px-2 py-0.5 font-mono text-[11px] text-muted-foreground">
                        S3_ENDPOINT
                    </span>
                </div>
                <div className="relative">
                    <div className="lr-b-ghost absolute inset-0 flex items-center justify-center gap-2 rounded-card border border-dashed border-border-strong text-[13px] text-muted-foreground opacity-0">
                        <Plus className="size-4" />
                        Bucket
                    </div>
                    <div className="lr-b-node rounded-card border border-border bg-card shadow-card">
                        <div className="flex items-center gap-3 border-b border-border p-4">
                            <Tile>
                                <HardDrive />
                            </Tile>
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="text-[14px] leading-5 font-semibold">uploads</span>
                                <span className="truncate type-small text-muted-foreground">Bucket product-images</span>
                            </span>
                            <span className="flex items-center gap-1.5 type-small">
                                <Dot />
                                Running
                            </span>
                        </div>
                        <div className="grid grid-cols-3 gap-2.5 p-4 sm:gap-3">
                            {pictures.map((p, i) => (
                                <span
                                    key={p.name}
                                    className="lr-b-file flex min-w-0 flex-col gap-1.5"
                                    style={{ '--i': i } as React.CSSProperties}
                                >
                                    <Picture index={i} />
                                    <span className="truncate font-mono text-[11px] text-muted-foreground">
                                        {p.name}
                                    </span>
                                </span>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </Moment>
    );
}

/** What an upload looks like in an app: the AWS SDK with the variables of the connection. */
export function UploadCode({ className }: { className?: string }) {
    const dim = 'text-muted-foreground';
    return (
        <pre
            tabIndex={0}
            role="region"
            aria-label="Upload a file with the AWS SDK for JavaScript"
            className={cn(
                'overflow-x-auto rounded-card border border-border bg-card p-5 font-mono text-[12.5px] leading-6 shadow-card sm:p-6 sm:text-[13px]',
                className,
            )}
        >
            <code>
                <span className={dim}>{'// The address and keys come from the connection.\n'}</span>
                {'const s3 = new S3Client({ forcePathStyle: true });\n\n'}
                {'await s3.send(new PutObjectCommand({\n'}
                {'  Bucket: process.env.S3_BUCKET,\n'}
                {"  Key: 'lamp.jpg',\n"}
                {'  Body: file,\n'}
                {'}));'}
            </code>
        </pre>
    );
}

/** A card with its picture on top and one title and sentence below. */
export function StorageCard({
    title,
    children,
    visual,
    className,
}: {
    title: string;
    children: ReactNode;
    visual: ReactNode;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'flex flex-col overflow-hidden rounded-[20px] border border-border bg-card shadow-card',
                className,
            )}
        >
            <div
                aria-hidden="true"
                className="flex h-[248px] items-center justify-center overflow-hidden bg-recessed px-5 sm:px-8"
            >
                {visual}
            </div>
            <div className="flex flex-col gap-2 border-t border-border p-6">
                <h3 className="text-[17px] leading-6 font-semibold tracking-[-0.01em]">{title}</h3>
                <p className="text-[15px] leading-6 text-pretty text-muted-foreground">{children}</p>
            </div>
        </div>
    );
}

export function AccessVisual() {
    return (
        <div className="flex w-full max-w-[460px] flex-col gap-3">
            <div className="rounded-card border border-border bg-card p-3.5 shadow-card">
                <div className="flex items-center gap-3">
                    <Tile>
                        <Globe />
                    </Tile>
                    <span className="flex min-w-0 flex-1 flex-col">
                        <span className="text-[14px] leading-5 font-semibold">product-images</span>
                        <span className="type-small text-muted-foreground">Public files</span>
                    </span>
                    <span className="flex h-5 w-9 items-center justify-end rounded-full bg-foreground p-0.5">
                        <span className="size-4 rounded-full bg-background" />
                    </span>
                </div>
                <div className="mt-3 truncate rounded-control bg-hover px-3 py-2 font-mono text-[11.5px]">
                    files.acme.dev/product-images/lamp.jpg
                </div>
            </div>
            <div className="flex items-center gap-3 rounded-card border border-border bg-card p-3.5 shadow-card">
                <Tile>
                    <Lock />
                </Tile>
                <span className="flex min-w-0 flex-1 flex-col">
                    <span className="text-[14px] leading-5 font-semibold">invoices</span>
                    <span className="type-small text-muted-foreground">Private</span>
                </span>
                <span className="flex h-5 w-9 items-center rounded-full bg-border-strong p-0.5">
                    <span className="size-4 rounded-full bg-card" />
                </span>
            </div>
        </div>
    );
}

export function CopyVisual() {
    const server = (name: string, kind: string) => (
        <div className="flex w-[41%] shrink-0 flex-col items-center">
            <Device render="server" width={200} fluid sizes="200px" />
            <span className="text-[14px] font-semibold">{name}</span>
            <span className="type-small text-muted-foreground">{kind}</span>
        </div>
    );
    // The render's canvas is empty above the server, so the margin centres what you see.
    return (
        <div className="-mx-3 -mt-14 flex w-[calc(100%+1.5rem)] max-w-[480px] items-center sm:-mx-5 sm:w-[calc(100%+2.5rem)]">
            {server('web-1', 'Bucket')}
            <span className="relative mt-3 min-w-0 flex-1">
                <span className="block border-t-[1.5px] border-dashed border-signal" />
                <span className="absolute inset-x-0 top-2 text-center font-mono text-[10.5px] leading-4 text-signal">
                    every minute
                </span>
            </span>
            {server('web-2', 'Copy')}
        </div>
    );
}

export function GrowVisual() {
    return (
        <div className="flex w-full max-w-[400px] flex-col gap-3">
            {[
                { name: 'Built-in disk', size: '80 GB', used: 82, width: '38%' },
                { name: 'Attached disk', size: '500 GB', used: 13, width: '100%' },
            ].map((disk) => (
                <div
                    key={disk.name}
                    className="flex flex-col gap-3 rounded-card border border-border bg-card p-4 shadow-card"
                >
                    <span className="flex items-baseline justify-between text-[13px]">
                        <span className="font-semibold">{disk.name}</span>
                        <span className="text-muted-foreground tabular-nums">{disk.size}</span>
                    </span>
                    <span style={{ width: disk.width }}>
                        <Bar used={disk.used} className="h-2.5" />
                    </span>
                </div>
            ))}
        </div>
    );
}

export function ProviderVisual() {
    return (
        <div className="w-full max-w-[460px] divide-y divide-border rounded-card border border-border bg-card shadow-card">
            {[
                { env: 'production', place: 'Cloudflare R2' },
                { env: 'staging', place: 'This server' },
                { env: 'preview pr-142', place: 'This server' },
            ].map((row) => (
                <div key={row.env} className="flex items-center gap-3 px-4 py-3.5 text-[13px]">
                    <span className="font-semibold">{row.env}</span>
                    <ArrowRight className="ml-auto size-3.5 text-faint" />
                    <span className="w-[98px] text-muted-foreground">{row.place}</span>
                </div>
            ))}
        </div>
    );
}

/* ---- Where data can live ----------------------------------------------- */

export function BuiltInVisual() {
    return (
        <div className="flex w-full flex-col items-center">
            <Device render="server" width={270} fluid sizes="270px" className="-mt-14" />
            <div className="-mt-3 flex w-full max-w-[290px] flex-col gap-2.5 rounded-card border border-border bg-card px-4 py-3 shadow-card">
                <span className="flex items-baseline justify-between">
                    <span className="text-[13px] leading-5 font-semibold">web-2</span>
                    <span className="type-small text-muted-foreground tabular-nums">47 GB free of 80 GB</span>
                </span>
                <Bar used={41} />
            </div>
        </div>
    );
}

export function AttachedVisual() {
    return (
        <div className="flex w-full flex-col items-center">
            <Device render="disk" width={250} fluid sizes="290px" className="-mt-8 origin-[50%_81%] scale-[1.15]" />
            <div className="-mt-3 flex w-full max-w-[290px] items-center gap-3 rounded-card border border-border bg-card py-2.5 pr-2.5 pl-4 shadow-card">
                <span className="flex min-w-0 flex-1 flex-col">
                    <span className="text-[13px] leading-5 font-semibold">New disk</span>
                    <span className="type-small text-muted-foreground">500 GB on web-2</span>
                </span>
                <span className="rounded-control bg-primary px-3 py-1.5 text-[12px] font-medium text-primary-foreground">
                    Use this disk
                </span>
            </div>
        </div>
    );
}

export function NetworkVisual() {
    return (
        <div className="flex w-full flex-col items-center">
            <Device render="nas" width={250} fluid sizes="250px" className="-mt-6" />
            <div className="-mt-3 flex w-full max-w-[290px] items-center gap-3 rounded-card border border-border bg-card py-2.5 pr-2.5 pl-4 shadow-card">
                <span className="flex min-w-0 flex-1 flex-col">
                    <span className="type-small text-muted-foreground">Address</span>
                    <span className="truncate font-mono text-[12px] leading-5">10.0.0.20:/volume1/apps</span>
                </span>
                <span className="rounded-control bg-primary px-3 py-1.5 text-[12px] font-medium text-primary-foreground">
                    Connect
                </span>
            </div>
        </div>
    );
}

/* ---- Moving ------------------------------------------------------------ */

/** A database slides from a full built-in disk to a larger one; the bar below shows when it is stopped. */
export function MoveMoment({ className }: { className?: string }) {
    return (
        <Moment
            className={cn(
                'overflow-hidden rounded-[24px] border border-border bg-gradient-to-b from-background to-recessed shadow-float',
                className,
            )}
            label="The database umami-db moves from the full built-in disk of web-1 to the larger data-disk. It runs while the data is copied, stops for the last changes and runs again on the new disk."
        >
            <div className="flex flex-col px-4 pt-8 pb-8 sm:px-12 sm:pt-12 sm:pb-12">
                <div className="relative mx-auto grid w-full max-w-[820px] grid-cols-2 gap-x-4 sm:gap-x-20">
                    <div className="h-[72px]" />
                    <div className="relative h-[72px]">
                        <div className="lr-m-service absolute inset-x-0 top-0 [--lr-gap:1rem] sm:[--lr-gap:5rem]">
                            <div className="mx-auto flex max-w-[250px] items-center gap-3 rounded-card border border-border bg-card p-3 shadow-float">
                                <Tile className="max-sm:hidden">
                                    <Database />
                                </Tile>
                                <span className="flex min-w-0 flex-1 flex-col">
                                    <span className="text-[14px] leading-5 font-semibold">umami-db</span>
                                    <span className="type-small text-muted-foreground">46 GB</span>
                                </span>
                                <span className="relative type-small">
                                    <span className="lr-m-running flex items-center gap-1.5">
                                        <Dot />
                                        <span className="max-sm:hidden">Running</span>
                                    </span>
                                    <span className="lr-m-stopped absolute inset-0 flex items-center gap-1.5 opacity-0">
                                        <span className="size-2 shrink-0 rounded-full bg-status-progress" />
                                        <span className="max-sm:hidden">Stopped</span>
                                    </span>
                                </span>
                            </div>
                        </div>
                    </div>
                    {[
                        { name: 'web-1', kind: 'Built-in disk, 80 GB', used: 28, before: 85, cls: 'lr-m-from' },
                        { name: 'data-disk', kind: 'Attached disk, 500 GB', used: 46, before: 37, cls: 'lr-m-to' },
                    ].map((disk, i) => (
                        <div key={disk.name} className="flex flex-col items-center">
                            {i === 0 ? (
                                <Device render="server" width={330} fluid sizes="330px" className="-mt-4 sm:-mt-9" />
                            ) : (
                                <Device render="disk" width={330} fluid sizes="330px" className="-mt-4 sm:-mt-9" />
                            )}
                            <span className="text-[15px] font-semibold">{disk.name}</span>
                            <span className="type-small text-muted-foreground">{disk.kind}</span>
                            <span className="mt-3 block w-full max-w-[230px]">
                                <Bar used={disk.used} before={disk.before} className="h-2" fill={disk.cls} />
                            </span>
                        </div>
                    ))}
                </div>
                <div className="mx-auto mt-10 w-full max-w-[820px] sm:mt-14">
                    <div className="lr-m-time flex gap-1">
                        <span className="h-2.5 flex-[62] rounded-l-full bg-status-ok" />
                        <span className="h-2.5 flex-[8] bg-status-progress" />
                        <span className="h-2.5 flex-[30] rounded-r-full bg-status-ok" />
                    </div>
                    {/* The middle label is centred under its segment (62% + half of 8%). */}
                    <div className="relative mt-3 flex justify-between text-[13px] leading-5">
                        <span>
                            <span className="block font-medium">Running</span>
                            <span className="text-muted-foreground">Data is copied</span>
                        </span>
                        <span className="absolute left-[66%] -translate-x-1/2 text-center max-sm:w-16">
                            <span className="block font-medium text-status-progress">Stopped</span>
                            <span className="text-muted-foreground">Last changes</span>
                        </span>
                        <span className="text-right max-sm:w-[4.5rem]">
                            <span className="block font-medium">Running</span>
                            <span className="text-muted-foreground">On the new disk</span>
                        </span>
                    </div>
                </div>
            </div>
        </Moment>
    );
}
