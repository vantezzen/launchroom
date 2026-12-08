import type { ReactNode } from 'react';
import { ArrowLeft, Ban, Check, Globe, KeyRound, Lock, ShieldCheck, X } from 'lucide-react';
import { LogoMark } from '@/components/logo';
import { cn } from '@/lib/cn';

/*
 * The security model in one picture (docs/21 §8, content/docs/teams-and-security/security-model).
 * Left: the dashboard signs instructions. Middle: the server fetches them, it never
 * listens. Right: every instruction passes three checks on the server before Docker
 * sees it, and a request outside the server's rules is refused there. Below: what
 * launchroom doesn't have, and the path of a visitor's request.
 * Colour carries meaning only (ok = passed, error = refused), always with an icon.
 */

function CheckStep({ title, text }: { title: string; text: string }) {
    return (
        <li className="flex items-start gap-3 rounded-[10px] border border-border bg-card px-3 py-2.5">
            <span className="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full bg-status-ok-soft text-status-ok">
                <Check className="size-3" strokeWidth={3} />
            </span>
            <span className="flex min-w-0 flex-col">
                <span className="text-[13px] font-medium">{title}</span>
                <span className="type-small text-muted-foreground">{text}</span>
            </span>
        </li>
    );
}

function Card({ className, children }: { className?: string; children: ReactNode }) {
    return (
        <div className={cn('flex flex-col rounded-card border border-border-strong bg-card shadow-card', className)}>
            {children}
        </div>
    );
}

function CardHead({ icon, title, sub }: { icon: ReactNode; title: string; sub: string }) {
    return (
        <div className="flex items-center gap-3 border-b border-border px-4 py-3">
            {icon}
            <div className="min-w-0">
                <p className="text-sm font-medium">{title}</p>
                <p className="type-small text-muted-foreground">{sub}</p>
            </div>
        </div>
    );
}

export function SecurityModelDiagram({ className }: { className?: string }) {
    return (
        <figure className={cn('m-0', className)}>
            <figcaption className="sr-only">
                The dashboard signs every instruction. Your server fetches the instructions over an outgoing connection
                and never listens for commands. Before anything reaches Docker, the server checks the signature, checks
                the request against its own rules and passes it through a guard that allows only the Docker calls
                launchroom needs. A request for a privileged container is refused on the server, even when the dashboard
                signed it. There is no SSH and no shell on the host. Visitors reach an app through the web firewall, and
                every environment has its own network.
            </figcaption>
            <div aria-hidden="true" className="flex flex-col gap-3">
                <div className="grid items-stretch gap-3 lg:grid-cols-[minmax(0,0.8fr)_132px_minmax(0,1.2fr)]">
                    <Card>
                        <CardHead
                            icon={<LogoMark className="size-5" />}
                            title="launchroom dashboard"
                            sub="Decides what should run"
                        />
                        <div className="flex flex-1 flex-col gap-2 p-4">
                            <div className="rounded-[10px] border border-border bg-recessed px-3 py-2.5 font-mono text-[12px] leading-5 text-muted-foreground">
                                <p className="text-foreground">desired state v418</p>
                                <p>web: 2 replicas, image @sha256</p>
                                <p>route: shop.example.com</p>
                                <p className="mt-1 flex items-center gap-1.5 text-foreground">
                                    <KeyRound className="size-3.5" />
                                    signed Ed25519
                                </p>
                            </div>
                            <p className="mt-auto type-small text-muted-foreground">
                                Has no login to your server and no way to run a command on it.
                            </p>
                        </div>
                    </Card>

                    <div className="flex flex-row items-center justify-center gap-2 py-1 lg:flex-col lg:py-0">
                        <ArrowLeft className="size-4 rotate-90 text-muted-foreground lg:rotate-0" />
                        <span className="text-center text-[13px] font-medium">Server fetches</span>
                        <span className="hidden h-px w-full border-t border-dashed border-border-strong lg:block" />
                        <span className="text-center type-small text-muted-foreground">
                            outgoing only, no open port
                        </span>
                    </div>

                    <Card>
                        <CardHead
                            icon={<ShieldCheck className="size-5 text-status-ok" />}
                            title="Your server"
                            sub="Checks every instruction itself"
                        />
                        <div className="flex flex-col gap-3 p-4">
                            <ol className="flex flex-col gap-2">
                                <CheckStep title="1. Signature" text="Signed with the key it pinned when it joined" />
                                <CheckStep
                                    title="2. The server’s own rules"
                                    text="No privileged containers, no host files, no host network"
                                />
                                <CheckStep
                                    title="3. Docker guard"
                                    text="Only the Docker calls launchroom needs, checked again"
                                />
                            </ol>
                            <div className="flex items-center gap-3 rounded-[10px] border border-status-error/40 bg-status-error-soft px-3 py-2.5">
                                <span className="grid size-5 shrink-0 place-items-center rounded-full bg-status-error text-white">
                                    <X className="size-3" strokeWidth={3} />
                                </span>
                                <span className="min-w-0 text-[13px]">
                                    <span className="font-mono">privileged: true</span>
                                    <span className="text-muted-foreground"> refused, even with a valid signature</span>
                                </span>
                            </div>
                        </div>
                    </Card>
                </div>

                <div className="grid gap-3 lg:grid-cols-2">
                    <Card className="p-4">
                        <p className="type-label text-muted-foreground">Not part of launchroom</p>
                        <ul className="mt-3 flex flex-wrap gap-2">
                            {['SSH from the dashboard', 'A shell on the host', 'A port that takes commands'].map(
                                (t) => (
                                    <li
                                        key={t}
                                        className="flex items-center gap-2 rounded-full border border-border bg-recessed px-3 py-1.5 text-[13px]"
                                    >
                                        <Ban className="size-3.5 text-muted-foreground" />
                                        {t}
                                    </li>
                                ),
                            )}
                        </ul>
                    </Card>
                    <Card className="p-4">
                        <p className="type-label text-muted-foreground">A visitor’s request</p>
                        <ol className="mt-3 flex flex-wrap items-center gap-2 text-[13px]">
                            <li className="flex items-center gap-2 rounded-full border border-border bg-recessed px-3 py-1.5">
                                <Globe className="size-3.5 text-muted-foreground" />
                                Visitor
                            </li>
                            <li className="text-muted-foreground">→</li>
                            <li className="flex items-center gap-2 rounded-full border border-border bg-recessed px-3 py-1.5">
                                <ShieldCheck className="size-3.5 text-muted-foreground" />
                                Web firewall
                            </li>
                            <li className="text-muted-foreground">→</li>
                            <li className="flex items-center gap-2 rounded-full border border-border bg-recessed px-3 py-1.5">
                                <Lock className="size-3.5 text-muted-foreground" />
                                App on its environment’s own network
                            </li>
                        </ol>
                    </Card>
                </div>
            </div>
        </figure>
    );
}
