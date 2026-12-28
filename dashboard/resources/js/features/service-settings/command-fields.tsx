import { parseArgv } from '@/lib/argv';
import { validPort } from '@/lib/port';
import { OverrideRow } from './override-row';

type FieldProps = {
    detected: string | null;
    value: string | null;
    onChange: (value: string | null) => void;
    disabled?: boolean;
    error?: string;
};

/*
 * The commands and the port of an app as Detected + Override. The Build and
 * Deploy settings of a saved service and "Build settings" on New project
 * show the same fields with the same words.
 */

export function InstallCommandField(props: FieldProps) {
    return <OverrideRow setting="install-command" label="Install" {...props} />;
}

export function BuildCommandField(props: FieldProps) {
    return (
        <OverrideRow
            setting="build-command"
            label="Build"
            detectedFallback="Nothing to build, or detected on the next build"
            {...props}
        />
    );
}

/** `kind` image: the command of a prebuilt image instead of a built app. */
export function StartCommandField({
    kind = 'app',
    detectedFallback,
    ...props
}: FieldProps & { kind?: 'app' | 'image'; detectedFallback?: string }) {
    return (
        <OverrideRow
            setting="start-command"
            label={kind === 'app' ? 'Start command' : 'Command'}
            detectedFallback={
                detectedFallback ??
                (kind === 'app'
                    ? 'Detected on the next build'
                    : 'The image’s own command')
            }
            helper="Runs without a shell: write sh -c '…' if you need one."
            {...props}
        />
    );
}

export function AppPortField(
    props: FieldProps & { detectedFallback?: string },
) {
    return (
        <OverrideRow
            setting="port"
            label="Port"
            type="number"
            detectedFallback="Read from the PORT your app listens on"
            {...props}
        />
    );
}

/** Why a typed command can't be used, or null. */
export function commandProblem(value: string | null): string | null {
    return value !== null && parseArgv(value) === null
        ? 'A quote is not closed. Commands run without a shell, so quotes only group words.'
        : null;
}

/** Why a typed port can't be used, or null. */
export function portProblem(value: string | null): string | null {
    return value !== null && validPort(value) === null
        ? 'Enter a port from 1 to 65535.'
        : null;
}
