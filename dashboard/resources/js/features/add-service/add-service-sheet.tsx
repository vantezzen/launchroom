import { router } from '@inertiajs/react';
import { useReactFlow } from '@xyflow/react';
import { ChevronLeft } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Logo } from '@/components/logo';
import { FormErrors } from '@/components/patterns/form-errors';
import { SidePanel } from '@/components/patterns/sheet';
import { Button } from '@/components/ui/button';
import { NODE_HEIGHT, NODE_WIDTH } from '@/features/canvas/auto-layout';
import { closeAddService, useAddService } from './store';
import services from '@/routes/projects/services';
import { CatalogPicker } from '@/features/templates/catalog-picker';
import { GitHubForm } from './github-form';
import { BucketForm } from './bucket-form';
import { ExternalForm } from './external-form';
import { DatabaseForm, ImageForm, ProcessForm } from './simple-forms';
import type { AddChoice as Choice } from './store';
import type { AddServicePayload } from './types';

export const choices: {
    id: Choice;
    /** The sheet's title once chosen. */
    heading: string;
    logo: string;
    title: string;
    description: string;
}[] = [
    {
        id: 'github',
        heading: 'Add a Git repository',
        logo: 'github',
        title: 'Git repository',
        description: 'From GitHub, GitLab or Gitea. Deploys on every push.',
    },
    {
        id: 'catalog',
        heading: 'Add from the catalog',
        logo: 'app',
        title: 'From the catalog',
        description: 'Apps and stacks, ready to run.',
    },
    {
        id: 'database',
        heading: 'Add a database',
        logo: 'postgres',
        title: 'Database',
        description:
            'Postgres, MySQL, MariaDB, Redis, Valkey, MongoDB, ClickHouse or Meilisearch.',
    },
    {
        id: 'bucket',
        heading: 'Add a bucket',
        logo: 's3',
        title: 'Bucket',
        description: 'S3-compatible storage for uploads and files.',
    },
    {
        id: 'external',
        heading: 'Add an external service',
        logo: 'cloud',
        title: 'External service',
        description: 'Connect your apps to something that runs elsewhere.',
    },
    {
        id: 'image',
        heading: 'Add a Docker image',
        logo: 'docker',
        title: 'Docker image',
        description: 'Any image from a registry.',
    },
    {
        id: 'worker',
        heading: 'Add a worker',
        logo: 'worker',
        title: 'Worker',
        description: 'Processes a queue for one of your apps.',
    },
    {
        id: 'cron',
        heading: 'Add a cron',
        logo: 'cron',
        title: 'Cron',
        description: 'Runs a command of an app or image on a schedule.',
    },
];

/** The fields of each form that show their own error; FormErrors has the rest. */
const SHOWN_ERRORS: Record<Choice, string[]> = {
    github: ['repository', 'branch', 'rootDirectory', 'name'],
    catalog: [],
    database: ['version', 'source', 'name', 'storage', 'connectTo*'],
    bucket: ['name', 'storage', 'buckets*'],
    external: ['name', 'keys', 'values*', 'connectTo*'],
    image: ['image', 'reference', 'source', 'name', 'port'],
    worker: ['parentServiceId', 'name', 'startCommand'],
    cron: ['parentServiceId', 'name', 'startCommand'],
};

/**
 * "Add a service" (docs/08 §1, U30): a Git repository, the catalog, a
 * database, a bucket, an external service, an image, a worker or a cron as two columns of equal rows
 * (icon, title, one line). The new service is staged and placed in the
 * middle of the visible canvas.
 */
export function AddServiceSheet({
    project,
    environment,
    engines,
    externalPresets,
    parents,
    consumers = [],
}: {
    project: string;
    environment: string;
    engines: App.Data.Canvas.DatabaseEngineOptionData[];
    /** Add a service → External service (D159); without them the choice is hidden. */
    externalPresets?: App.Data.External.ExternalPresetOptionData[];
    parents: { id: string; name: string; kind: 'app' | 'image' }[];
    /** Services a new database can connect to right away. */
    consumers?: { id: string; name: string; logo: string }[];
}) {
    const {
        open,
        position,
        choice: requested,
        parent: requestedParent,
    } = useAddService();
    const flow = useReactFlow();
    const [choice, setChoice] = useState<Choice | null>(null);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    useEffect(() => {
        if (open) {
            setChoice(requested);
            setErrors({});
        }
    }, [open, requested]);

    const placement = () => {
        if (position) {
            return position;
        }

        const pane = document.querySelector('.launchroom-canvas');
        const rect = pane?.getBoundingClientRect();
        const center = rect
            ? flow.screenToFlowPosition({
                  x: rect.left + rect.width / 2,
                  y: rect.top + rect.height / 2,
              })
            : { x: 0, y: 0 };
        // Nudge off existing nodes at the same spot.
        const taken = flow
            .getNodes()
            .some(
                (node) =>
                    Math.abs(node.position.x - (center.x - NODE_WIDTH / 2)) <
                        NODE_WIDTH &&
                    Math.abs(node.position.y - (center.y - NODE_HEIGHT / 2)) <
                        NODE_HEIGHT,
            );

        return {
            x: Math.round(
                center.x - NODE_WIDTH / 2 + (taken ? NODE_WIDTH + 48 : 0),
            ),
            y: Math.round(center.y - NODE_HEIGHT / 2),
        };
    };

    const submit = (payload: AddServicePayload) => {
        setProcessing(true);
        setErrors({});
        router.post(
            services.store([project, environment]).url,
            { ...payload, position: placement() },
            {
                onSuccess: () => closeAddService(),
                onError: (failed) => setErrors(failed),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const selected = choices.find((item) => item.id === choice);
    const formProps = { submit, processing, errors };

    return (
        <SidePanel
            open={open}
            onOpenChange={(next) => !next && closeAddService()}
            size="md"
            title={selected?.heading ?? 'Add a service'}
            description={
                choice === 'external'
                    ? 'Apps get its values when you apply your changes.'
                    : 'It starts when you apply your changes.'
            }
            media={
                selected ? (
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        className="-ml-1.5"
                        aria-label="Back to service types"
                        onClick={() => {
                            setChoice(null);
                            setErrors({});
                        }}
                    >
                        <ChevronLeft />
                    </Button>
                ) : undefined
            }
        >
            <div className="flex flex-col gap-4 px-5 py-5">
                {choice === null && (
                    <ul
                        aria-label="What to add"
                        className="grid gap-2 sm:grid-cols-2"
                    >
                        {choices
                            .filter(
                                (item) =>
                                    item.id !== 'external' ||
                                    (externalPresets ?? []).length > 0,
                            )
                            .map((item) => (
                                <li key={item.id} className="flex">
                                    <button
                                        type="button"
                                        onClick={() => setChoice(item.id)}
                                        className="flex w-full items-start gap-3 rounded-xl border bg-card p-3.5 text-left transition-colors duration-fast hover:border-border-strong hover:bg-hover/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none max-sm:min-h-14"
                                    >
                                        <Logo
                                            kind={item.logo}
                                            size={32}
                                            decorative
                                        />
                                        <span className="flex min-w-0 flex-col gap-0.5">
                                            <span className="type-label">
                                                {item.title}
                                            </span>
                                            <span className="type-small text-muted-foreground">
                                                {item.description}
                                            </span>
                                        </span>
                                    </button>
                                </li>
                            ))}
                    </ul>
                )}
                {choice === 'github' && (
                    <GitHubForm project={project} {...formProps} />
                )}
                {choice === 'catalog' && (
                    <CatalogPicker
                        project={project}
                        environment={environment}
                        onDone={() => closeAddService()}
                    />
                )}
                {choice === 'image' && <ImageForm {...formProps} />}
                {choice === 'database' && (
                    <DatabaseForm
                        engines={engines}
                        consumers={consumers}
                        {...formProps}
                    />
                )}
                {choice === 'bucket' && <BucketForm {...formProps} />}
                {choice === 'external' && (
                    <ExternalForm
                        presets={externalPresets ?? []}
                        consumers={consumers}
                        {...formProps}
                    />
                )}
                {(choice === 'worker' || choice === 'cron') && (
                    <ProcessForm
                        key={`${choice}-${requestedParent ?? ''}`}
                        kind={choice}
                        defaultParent={requestedParent}
                        parents={
                            choice === 'worker'
                                ? parents.filter(
                                      (parent) => parent.kind === 'app',
                                  )
                                : parents
                        }
                        {...formProps}
                    />
                )}
                {choice !== null && (
                    <FormErrors
                        errors={errors}
                        shown={SHOWN_ERRORS[choice]}
                        title="The service wasn’t added"
                    />
                )}
            </div>
        </SidePanel>
    );
}
