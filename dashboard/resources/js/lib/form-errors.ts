/** Validation errors by field path, as Inertia hands them over. */
export type FormErrorBag = Record<string, string>;

export type UnshownError = {
    /** What the error is about, when the message alone doesn't say ("api, STRIPE_KEY"). */
    subject: string | null;
    message: string;
};

/**
 * The errors no field of the form shows. `shown` lists the paths that have
 * their own message on the page; `*` at the end covers everything below.
 */
export function unshownErrors(
    errors: FormErrorBag,
    shown: string[],
    subject: (path: string) => string | null = () => null,
): UnshownError[] {
    const unshown = new Map<string, UnshownError>();

    for (const [path, message] of Object.entries(errors)) {
        if (shown.some((pattern) => covers(pattern, path))) {
            continue;
        }

        const error = {
            subject: subject(path),
            message: readableError(path, message),
        };
        unshown.set(`${error.subject}\0${error.message}`, error);
    }

    return [...unshown.values()];
}

function covers(pattern: string, path: string): boolean {
    return pattern.endsWith('*')
        ? path.startsWith(pattern.slice(0, -1))
        : path === pattern;
}

/** "The apps.0.externals field is required." without the place in the list. */
export function readableError(path: string, message: string): string {
    const place = /^(?:[^.]+\.\d+\.)+/.exec(path)?.[0];

    return place ? message.replaceAll(place, '') : message;
}
