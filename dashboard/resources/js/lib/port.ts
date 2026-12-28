/** The port a field holds, or null when it isn't one. */
export function validPort(value: string): number | null {
    const port = Number(value);

    return /^\d{1,5}$/.test(value) && port >= 1 && port <= 65535 ? port : null;
}
