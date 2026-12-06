import { ArrowRight, ShieldCheck } from 'lucide-react';
import { Section } from '@/components/patterns/section';
import { StatusPill } from '@/components/status';
import type { StatusState } from '@/components/status';

type Patch = App.Data.Deployments.DeploymentSecurityPatchData;

const ecosystemLabel: Record<string, string> = {
    npm: 'npm',
    packagist: 'Composer',
    binary: 'Runtime',
    go: 'Runtime',
};

function pill(patch: Patch): { state: StatusState; label: string } {
    if (patch.rebuild) {
        return { state: 'active', label: 'Rebuilt' };
    }

    if (patch.status === null) {
        return { state: 'progress', label: 'Checking' };
    }

    return patch.status === 'applied'
        ? { state: 'active', label: 'Updated' }
        : { state: 'idle', label: 'Not updated' };
}

/**
 * "Security updates" of a deployment (D140): what its build patched and
 * what it left alone, each with the sentence of the build log. The
 * repository is never changed, so applied rows name the lockfile change
 * to make.
 */
export function SecurityPatchesCard({
    patches,
    automatic,
}: {
    patches: Patch[];
    /** Started by launchroom (trigger security_update). */
    automatic: boolean;
}) {
    if (patches.length === 0) {
        return null;
    }

    const applied = patches.filter((patch) => patch.status === 'applied');
    const description = automatic
        ? 'launchroom rebuilt the live version with these fixes. Your repository stays as it is.'
        : applied.length > 0
          ? 'This build installs fixed versions. Your repository stays as it is.'
          : 'Fixes this build was asked to install.';

    return (
        <Section
            id="security-updates"
            title="Security updates"
            description={description}
        >
            <ul className="flex flex-col divide-y rounded-xl border bg-card">
                {patches.map((patch) => {
                    const status = pill(patch);

                    return (
                        <li
                            key={`${patch.ecosystem}:${patch.name}:${patch.from}`}
                            className="flex flex-col gap-1.5 px-4 py-3 sm:flex-row sm:items-start sm:gap-4"
                        >
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-lg border bg-recessed text-muted-foreground max-sm:hidden">
                                <ShieldCheck
                                    aria-hidden="true"
                                    className="size-4"
                                />
                            </span>
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                    <span className="truncate type-label">
                                        {patch.name}
                                    </span>
                                    <span className="type-small text-muted-foreground">
                                        {ecosystemLabel[patch.ecosystem] ??
                                            patch.ecosystem}
                                    </span>
                                    <span className="flex items-center gap-1 type-mono-small text-muted-foreground">
                                        {patch.from}
                                        <ArrowRight
                                            aria-label="to"
                                            className="size-3"
                                        />
                                        <span
                                            className={
                                                patch.status === 'applied'
                                                    ? 'text-foreground'
                                                    : undefined
                                            }
                                        >
                                            {patch.to ?? patch.fixed}
                                        </span>
                                    </span>
                                </div>
                                <p className="type-small text-muted-foreground">
                                    {patch.sentence}
                                </p>
                            </div>
                            <StatusPill
                                state={status.state}
                                label={status.label}
                                className="self-start"
                            />
                        </li>
                    );
                })}
            </ul>
        </Section>
    );
}
