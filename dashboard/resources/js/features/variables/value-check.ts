/**
 * What the variable dialog warns about in a pasted value (U32): stray
 * spaces or a trailing new line are stored as typed and most apps don't
 * expect them. Null when the value looks clean.
 */
export function valueWarning(value: string): string | null {
    if (value === '') {
        return null;
    }

    if (/\r?\n$/.test(value)) {
        return 'The value ends with a new line. Most apps don’t expect one, so check that it belongs there.';
    }

    if (value !== value.trim()) {
        return /^\s/.test(value)
            ? 'The value starts with a space. It is stored as typed.'
            : 'The value ends with a space. It is stored as typed.';
    }

    return null;
}

/**
 * What applying a staged variable does to the service (U32): build-time
 * values need a new build, runtime ones restart the same build.
 */
export function stagedVariableEffect(row: {
    exposure: App.Enums.VariableExposure;
    browserInlined: boolean;
}): string {
    return row.browserInlined || row.exposure !== 'runtime'
        ? 'needs a new build'
        : 'restarts with the same build';
}
