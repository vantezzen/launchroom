import { Link } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Page } from '@/components/patterns/page';
import { Status, StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatMemory } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    create as serversCreate,
    index as serversIndex,
} from '@/routes/servers';
import { needsServer } from './no-server-notice';

type Readiness = App.Data.Projects.ServerReadinessData;
type Room = App.Data.Templates.ServerRoomData;

/** Cards of the page, and the ones that hold rows with hairlines between them. */
export const CARD = 'overflow-hidden rounded-[14px] border bg-card shadow-card';
export const ROWS = `${CARD} divide-y`;
export const ROW = 'flex items-center gap-3.5 px-4 py-3.5';

/**
 * "Check and deploy" (docs/08 §13.3): what will be created on the left, the
 * server with the address and the button on the right. In a narrow window
 * the server moves above the settings and the button into a bar at the
 * bottom.
 */
export function CheckLayout({
    media,
    name,
    onNameChange,
    nameError,
    source,
    change,
    picture,
    addresses,
    readiness,
    room,
    warning,
    summary,
    problem,
    reason,
    busy,
    onSubmit,
    children,
}: {
    media: ReactNode;
    name: string;
    onNameChange: (name: string) => void;
    nameError?: string;
    /** The repository with its branch, or the image. */
    source: ReactNode;
    change: { what: string; onClick: () => void };
    picture: ReactNode;
    /** null: nothing gets an address. Hostnames are null until they are known. */
    addresses: (string | null)[] | null;
    readiness: Readiness;
    room: Room | null;
    /** What doesn't work after the deploy, in a few words. */
    warning?: string | null;
    /** "1 app and 1 database". */
    summary: string;
    /** What the project can't be created with. */
    problem: string | null;
    /** Why it can't be deployed yet. */
    reason: string | null;
    busy: boolean;
    onSubmit: (deploy: boolean) => void;
    children: ReactNode;
}) {
    const shown = problem ?? reason;
    const noServer = needsServer(readiness);
    const deploy = (id: string, className?: string) => (
        <Button
            type="button"
            disabled={busy || shown !== null}
            aria-describedby={shown !== null ? id : undefined}
            className={className}
            onClick={() => onSubmit(true)}
        >
            {busy && <Spinner />}
            Create and deploy
        </Button>
    );
    const create = (className?: string) => (
        <Button
            type="button"
            variant="ghost"
            disabled={busy || problem !== null}
            className={className}
            onClick={() => onSubmit(false)}
        >
            Create without deploying
        </Button>
    );

    return (
        <Page size="wide" className="@container gap-7">
            <header className="flex flex-wrap items-center gap-x-4 gap-y-3">
                {media}
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <ProjectName
                        name={name}
                        onChange={onNameChange}
                        error={nameError}
                    />
                    <div className="flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1.5 type-mono-small text-muted-foreground">
                        {source}
                    </div>
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    onClick={change.onClick}
                    className="shrink-0 gap-1"
                >
                    Change
                    <span className="sr-only @xl:not-sr-only">
                        {change.what}
                    </span>
                </Button>
            </header>

            <div className="grid items-start gap-7 @4xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="order-2 flex min-w-0 flex-col gap-7 @4xl:order-1">
                    {children}
                </div>

                <aside
                    aria-label="Server and address"
                    className="order-1 grid min-w-0 overflow-hidden rounded-[14px] border bg-card shadow-card @2xl:grid-cols-[300px_minmax(0,1fr)] @4xl:sticky @4xl:top-6 @4xl:order-2 @4xl:grid-cols-1"
                >
                    <div className="border-b @2xl:border-r @2xl:border-b-0 @4xl:border-r-0 @4xl:border-b">
                        {picture}
                    </div>
                    <div className="flex min-w-0 flex-col gap-4 p-4">
                        {addresses !== null && (
                            <div className="hidden flex-col gap-1 @xl:flex">
                                <p className="type-small text-muted-foreground">
                                    {addresses.length > 1
                                        ? 'Free addresses'
                                        : 'Free address'}
                                </p>
                                <Addresses
                                    addresses={addresses}
                                    noServer={noServer}
                                />
                            </div>
                        )}
                        <div className="flex flex-col gap-1">
                            <p className="type-small text-muted-foreground">
                                Server
                            </p>
                            <ServerLine readiness={readiness} room={room} />
                        </div>
                        {warning && (
                            <p className="flex items-center gap-2 rounded-lg bg-status-progress-soft px-2.5 py-2 type-small text-foreground">
                                <StatusIcon state="warning" />
                                {warning}
                            </p>
                        )}
                        <div className="hidden flex-col gap-1.5 text-center @4xl:flex">
                            {deploy('deploy-reason', 'h-10 w-full')}
                            <p
                                id="deploy-reason"
                                aria-live="polite"
                                className="type-small text-muted-foreground empty:hidden"
                            >
                                {shown}
                            </p>
                            {create('w-full')}
                        </div>
                    </div>
                </aside>
            </div>

            {create('order-3 -mt-2 w-full @xl:hidden')}

            <div className="sticky bottom-(--phone-nav-h) z-20 order-4 -mx-4 -mb-12 flex flex-col gap-2 border-t bg-card px-4 py-3 sm:-mx-6 sm:px-6 lg:-mx-8 lg:-mb-16 lg:px-8 @xl:flex-row @xl:items-center @4xl:hidden">
                <div className="flex min-w-0 flex-1 flex-col">
                    <span className="hidden type-label @xl:inline">
                        {summary}
                    </span>
                    {addresses !== null && (
                        <span className="type-mono-small text-muted-foreground @xl:hidden">
                            <Addresses
                                addresses={addresses.slice(0, 1)}
                                noServer={noServer}
                            />
                        </span>
                    )}
                    <span
                        id="deploy-reason-bar"
                        aria-live="polite"
                        className="type-small text-muted-foreground empty:hidden"
                    >
                        {shown}
                    </span>
                </div>
                {create('hidden @xl:inline-flex')}
                {deploy('deploy-reason-bar', 'h-11 @xl:h-9')}
            </div>
        </Page>
    );
}

/** The project's name as the page title; the pencil turns it into a field. */
function ProjectName({
    name,
    onChange,
    error,
}: {
    name: string;
    onChange: (name: string) => void;
    error?: string;
}) {
    const [editing, setEditing] = useState(false);
    const [before, setBefore] = useState(name);
    const pencil = useRef<HTMLButtonElement>(null);
    const heading = useRef<HTMLHeadingElement>(null);

    // The start screen's field had the focus and is gone.
    useEffect(() => heading.current?.focus({ preventScroll: true }), []);

    const open = editing || error !== undefined || name.trim() === '';
    const close = () => {
        setEditing(false);
        window.requestAnimationFrame(() => pencil.current?.focus());
    };

    if (open) {
        return (
            <div className="flex flex-col gap-1">
                <label htmlFor="project-name" className="sr-only">
                    Project name
                </label>
                <input
                    id="project-name"
                    value={name}
                    maxLength={100}
                    autoFocus={editing}
                    autoComplete="off"
                    spellCheck={false}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? 'project-name-error' : undefined}
                    onChange={(event) => onChange(event.target.value)}
                    onBlur={() => setEditing(false)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            close();
                        } else if (event.key === 'Escape') {
                            onChange(before);
                            close();
                        }
                    }}
                    className={cn(
                        '-mx-2 w-full max-w-md rounded-md border border-border-strong bg-card px-2 type-title outline-none focus-visible:ring-2 focus-visible:ring-ring',
                        error && 'border-status-error',
                    )}
                />
                {error && (
                    <p
                        id="project-name-error"
                        className="type-small text-status-error"
                    >
                        {error}
                    </p>
                )}
            </div>
        );
    }

    return (
        <div className="flex min-w-0 items-center gap-1.5">
            <h1
                ref={heading}
                tabIndex={-1}
                className="truncate type-title outline-none"
            >
                {name}
            </h1>
            <Button
                ref={pencil}
                type="button"
                variant="ghost"
                size="icon-sm"
                aria-label="Change the project name"
                onClick={() => {
                    setBefore(name);
                    setEditing(true);
                }}
            >
                <Pencil aria-hidden="true" className="text-muted-foreground" />
            </Button>
        </div>
    );
}

function Addresses({
    addresses,
    noServer,
}: {
    addresses: (string | null)[];
    noServer: boolean;
}) {
    const known = addresses.filter((address) => address !== null);

    if (known.length === 0) {
        return (
            <span className="type-small text-muted-foreground">
                {noServer
                    ? 'Shown once a server is connected'
                    : 'Shown once the project is created'}
            </span>
        );
    }

    return known.map((address) => {
        const cut = address.indexOf('.') + 1;

        return (
            <span
                key={address}
                className="block type-mono-small leading-[18px] [overflow-wrap:anywhere] text-foreground"
            >
                {address.slice(0, cut)}
                <wbr />
                {address.slice(cut)}
            </span>
        );
    });
}

function ServerLine({
    readiness,
    room,
}: {
    readiness: Readiness;
    room: Room | null;
}) {
    if (!needsServer(readiness)) {
        return (
            <span className="flex flex-wrap items-baseline gap-x-2">
                <Status
                    state="active"
                    label={room?.server ?? 'Ready'}
                    className="type-label"
                />
                {room?.freeMb != null && (
                    <span className="type-small text-muted-foreground">
                        {formatMemory(room.freeMb)} memory free
                    </span>
                )}
            </span>
        );
    }

    const waiting = readiness.waitingForApproval > 0;

    return (
        <span className="flex min-w-0 flex-wrap items-center justify-between gap-2 type-label">
            {waiting ? 'Waiting for approval' : 'No server yet'}
            {readiness.canAddServer && (
                <Button asChild variant="outline" size="sm">
                    <Link href={waiting ? serversIndex() : serversCreate()}>
                        {!waiting && <Plus aria-hidden="true" />}
                        {waiting ? 'Open Servers' : 'Add a server'}
                    </Link>
                </Button>
            )}
        </span>
    );
}

/** Why the team can't deploy yet, or null. */
export function serverReason(readiness: Readiness): string | null {
    if (!needsServer(readiness)) {
        return null;
    }

    return readiness.waitingForApproval > 0
        ? 'The server needs approval'
        : readiness.canAddServer
          ? 'Needs a server'
          : 'Needs a server, which an owner of the team adds';
}
