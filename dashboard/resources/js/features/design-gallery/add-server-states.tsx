import { useState } from 'react';
import type { ReactNode } from 'react';
import { Wizard } from '@/components/patterns/wizard';
import {
    ADD_SERVER_STEPS,
    MachineTiles,
    NeedAServer,
    RolePicker,
    roleSummary,
} from '@/features/servers/add-server';
import type { Machine } from '@/features/servers/add-server';
import {
    ConnectStep,
    ExpiredCommand,
} from '@/features/servers/add-server-connect';

const URL = 'https://203-0-113-10.sslip.io';
const VARS = `LR_JOIN_TOKEN=lr_jt_wYQrh4Dvdlnc6euBnuThkuRvYWj9WA8a9QygQHJ5WVg LR_CP_KEY=ed25519:yGLcmFhMeB8tbmbA48Sf6aNZddTO5SGRxdSecCHau5s= LR_CONTROL_PLANE_URL=${URL}`;
const COMMANDS = {
    linux: `curl -fsSL ${URL}/install/server.sh | sudo env ${VARS} sh`,
    mac: `curl -fsSL ${URL}/install/server.sh | env ${VARS} sh`,
};
const IN_30_MIN = new Date(Date.now() + 30 * 60_000).toISOString();

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

function Step3({
    machine,
    children,
}: {
    machine: Machine;
    children: ReactNode;
}) {
    return (
        <Wizard
            steps={ADD_SERVER_STEPS.map((s, i) => ({
                ...s,
                summary:
                    i === 0
                        ? machine === 'mac'
                            ? 'Mac'
                            : 'Cloud server'
                        : i === 1
                          ? roleSummary(
                                machine === 'mac'
                                    ? ['build']
                                    : ['runtime', 'edge'],
                            )
                          : undefined,
            }))}
            current={2}
        >
            {children}
        </Wizard>
    );
}

/** Add server (D116): every step and wait state of the wizard. */
export default function AddServerStates() {
    const [machine, setMachine] = useState<Machine | null>('cloud');
    const [roles, setRoles] = useState<App.Enums.ServerRole[]>([
        'runtime',
        'edge',
    ]);

    return (
        <div className="flex max-w-3xl flex-col gap-10">
            <State label="1 What is it, with the way to get a server">
                <div className="flex flex-col gap-4">
                    <MachineTiles value={machine} onChange={setMachine} />
                    <NeedAServer />
                </div>
            </State>
            <State label="2 What it does">
                <RolePicker value={roles} onChange={setRoles} />
            </State>
            <State label="3 Connect, Linux (cloud server)">
                <Step3 machine="cloud">
                    <ConnectStep
                        commands={COMMANDS}
                        machine="cloud"
                        expiresAt={IN_30_MIN}
                        controlPlaneUrl={URL}
                    />
                </Step3>
            </State>
            <State label="3 Connect, Mac">
                <Step3 machine="mac">
                    <ConnectStep
                        commands={COMMANDS}
                        machine="mac"
                        expiresAt={IN_30_MIN}
                        controlPlaneUrl={URL}
                    />
                </Step3>
            </State>
            <State label="3 Not connecting after a while">
                <Step3 machine="cloud">
                    <ConnectStep
                        commands={COMMANDS}
                        machine="cloud"
                        expiresAt={IN_30_MIN}
                        controlPlaneUrl={URL}
                        waitSeconds={0}
                    />
                </Step3>
            </State>
            <State label="3 Command already shown (page reloaded)">
                <Step3 machine="cloud">
                    <ConnectStep
                        commands={null}
                        machine="cloud"
                        expiresAt={IN_30_MIN}
                        controlPlaneUrl={URL}
                    />
                </Step3>
            </State>
            <State label="3 Command expired">
                <Step3 machine="cloud">
                    <ExpiredCommand machine="cloud" />
                </Step3>
            </State>
        </div>
    );
}
