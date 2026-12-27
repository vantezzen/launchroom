import { Head, router, useForm, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { Page, PageHeader } from '@/components/patterns/page';
import { Wizard } from '@/components/patterns/wizard';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { listNames } from '@/lib/format';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    ADD_SERVER_DESCRIPTION,
    ADD_SERVER_STEPS,
    MachineTiles,
    NeedAServer,
    machine as findMachine,
    RolePicker,
} from '@/features/servers/add-server';
import type { Machine } from '@/features/servers/add-server';
import { PublicEntryExplainer } from '@/features/servers/public-entry';
import { RoleHints, roleHintKey } from '@/features/servers/role-hints';
import { create, index } from '@/routes/servers';
import { store } from '@/routes/servers/enrollments';

type Props = {
    roles: App.Enums.ServerRole[];
    serverCount: number;
    /** Network storage that stops answering once the servers share a private network. */
    losesStorage: string[];
    /** Keyed by roleHintKey(machine, roles). */
    roleHints: Record<string, App.Data.Servers.RoleHintData[]>;
    /** The dashboard's own server still runs beside another proxy (D141). */
    controlPlaneBesideProxy: boolean;
    /** Servers behind NAT that a public server in front would serve (D151). */
    publicEntry: App.Data.Servers.PublicEntryData;
};

function query(url: string): URLSearchParams {
    return new URLSearchParams(url.split('?')[1] ?? '');
}

/**
 * Add a server (flows §10, direction §9.13): pick the kind of machine,
 * what it should do, then one command and a live wait (the enrolment
 * page). The step is in the URL.
 */
export default function CreateServer({
    serverCount,
    roleHints,
    controlPlaneBesideProxy,
    publicEntry,
    losesStorage,
}: Props) {
    const { url } = usePage();
    const params = query(url);
    const picked = findMachine(params.get('machine'));
    const step = params.get('step') === 'roles' && picked ? 1 : 0;

    const form = useForm<{
        roles: App.Enums.ServerRole[];
        name: string;
        machine: Machine | null;
        losesStorageAck: boolean;
    }>({
        roles: picked?.roles ?? ['runtime'],
        name: '',
        machine: picked?.value ?? null,
        losesStorageAck: false,
    });

    const goTo = (next: 0 | 1, machine: Machine | null = form.data.machine) =>
        router.get(
            create().url,
            next === 1 && machine
                ? { step: 'roles', machine }
                : machine
                  ? { machine }
                  : {},
            { preserveState: true, preserveScroll: true, replace: false },
        );

    const chooseMachine = (value: Machine) => {
        const m = findMachine(value);
        form.setData((data) => ({
            ...data,
            machine: value,
            roles: m?.roles ?? data.roles,
        }));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(store().url);
    };

    const machine = findMachine(form.data.machine);

    return (
        <>
            <Head title="Add a server" />

            <Page size="narrow">
                <PageHeader
                    title="Add a server"
                    description={ADD_SERVER_DESCRIPTION}
                />

                {controlPlaneBesideProxy && (
                    <Callout
                        tone="warning"
                        title="Switch this server first, or add the server after the switch"
                    >
                        A new server connects to the dashboard at its own
                        address, which launchroom serves once its server has
                        switched to ports 80 and 443.
                    </Callout>
                )}

                <Wizard
                    steps={ADD_SERVER_STEPS.map((s, i) => ({
                        ...s,
                        summary: i === 0 && machine ? machine.label : undefined,
                    }))}
                    current={step}
                    onStepSelect={() => goTo(0)}
                    footer={
                        step === 0 ? (
                            <Button
                                type="button"
                                disabled={form.data.machine === null}
                                onClick={() => goTo(1)}
                            >
                                Continue
                                <ArrowRight aria-hidden="true" />
                            </Button>
                        ) : (
                            <Button
                                type="submit"
                                form="add-server"
                                disabled={
                                    form.processing ||
                                    form.data.roles.length === 0
                                }
                            >
                                {form.processing && <Spinner />}
                                Get the command
                                <ArrowRight aria-hidden="true" />
                            </Button>
                        )
                    }
                >
                    {step === 0 ? (
                        <div className="flex flex-col gap-4">
                            <div className="flex flex-col gap-1">
                                <h2 className="type-heading">Machine type</h2>
                                <p className="type-small text-muted-foreground">
                                    Sets the default roles. Hardware is detected
                                    when the server connects.
                                </p>
                            </div>
                            <MachineTiles
                                value={form.data.machine}
                                onChange={chooseMachine}
                            />
                            <NeedAServer />
                        </div>
                    ) : (
                        <form
                            id="add-server"
                            onSubmit={submit}
                            className="flex flex-col gap-6"
                        >
                            <div className="flex flex-col gap-4">
                                <div className="flex flex-col gap-1">
                                    <h2 className="type-heading">Roles</h2>
                                    <p className="type-small text-muted-foreground">
                                        {machine?.hint}
                                    </p>
                                </div>
                                <RolePicker
                                    value={form.data.roles}
                                    onChange={(roles) =>
                                        form.setData('roles', roles)
                                    }
                                    limits={machine?.limits}
                                />
                                <InputError
                                    message={
                                        form.errors.roles ??
                                        form.errors['roles.0' as 'roles']
                                    }
                                />
                                {form.data.machine === 'entry' && (
                                    <PublicEntryExplainer entry={publicEntry} />
                                )}
                                <RoleHints
                                    hints={
                                        roleHints[
                                            roleHintKey(
                                                form.data.machine,
                                                form.data.roles,
                                            )
                                        ] ?? []
                                    }
                                />
                                {serverCount === 1 && (
                                    <p className="type-small text-muted-foreground">
                                        When a second server joins, launchroom
                                        connects your servers over a private
                                        network.
                                    </p>
                                )}
                            </div>
                            {losesStorage.length > 0 && (
                                <Callout
                                    tone="warning"
                                    title={`${listNames(losesStorage)} will stop answering`}
                                >
                                    <p>
                                        Its address belongs to a private network
                                        like Tailscale. launchroom’s private
                                        network uses the same addresses, so your
                                        server can’t reach it there any more.
                                        Change it to an address in your local
                                        network first, or mount the share on the
                                        server.
                                    </p>
                                    <label className="flex items-start gap-2.5 type-body text-foreground">
                                        <Checkbox
                                            className="mt-0.5"
                                            checked={form.data.losesStorageAck}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'losesStorageAck',
                                                    checked === true,
                                                )
                                            }
                                        />
                                        Add the server anyway
                                    </label>
                                    <InputError
                                        message={form.errors.losesStorageAck}
                                    />
                                </Callout>
                            )}
                            <div className="grid max-w-sm gap-1.5">
                                <label htmlFor="name" className="type-label">
                                    Name{' '}
                                    <span className="font-normal text-muted-foreground">
                                        (optional)
                                    </span>
                                </label>
                                <Input
                                    id="name"
                                    value={form.data.name}
                                    maxLength={64}
                                    autoComplete="off"
                                    placeholder="Leave empty to use its hostname"
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                />
                                <InputError message={form.errors.name} />
                            </div>
                        </form>
                    )}
                </Wizard>
            </Page>
        </>
    );
}

CreateServer.layout = {
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: 'Add server', href: create() },
    ],
};
