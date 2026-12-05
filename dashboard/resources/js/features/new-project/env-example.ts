/**
 * `.env.example` keys on the import page (U09a): which ones to offer as
 * inputs and whether each starts as a secret.
 */

const SECRET_SUFFIXES = ['_KEY', '_SECRET', '_TOKEN', '_DSN'];

/** `App\Enums\VariableExposure::BROWSER_INLINED_PREFIXES` / `RUNTIME_PREFIXES`. */
const BROWSER_INLINED = [
    'NEXT_PUBLIC_',
    'VITE_',
    'PUBLIC_',
    'REACT_APP_',
    'EXPO_PUBLIC_',
    'GATSBY_',
];
const RUNTIME_ONLY = ['NUXT_PUBLIC_'];

/** Keys launchroom sets for every service itself. */
const SET_BY_LAUNCHROOM = ['PORT'];

export function isBrowserInlined(key: string): boolean {
    const upper = key.toUpperCase();

    return (
        !RUNTIME_ONLY.some((prefix) => upper.startsWith(prefix)) &&
        BROWSER_INLINED.some((prefix) => upper.startsWith(prefix))
    );
}

/**
 * Mirror of `App\Enums\VariableType::suggestFor`: `*_KEY`, `*_SECRET`,
 * `*_TOKEN`, `*_DSN` and anything with PASSWORD start as secrets; keys the
 * browser build inlines never do. tests/Fixtures/secret-key-vectors.json
 * keeps both equal.
 */
export function suggestSecret(key: string): boolean {
    if (isBrowserInlined(key)) {
        return false;
    }

    const upper = key.toUpperCase();

    return (
        SECRET_SUFFIXES.some((suffix) => upper.endsWith(suffix)) ||
        upper.includes('PASSWORD') ||
        ['SECRET', 'TOKEN', 'DSN'].includes(upper)
    );
}

/**
 * The keys to offer as inputs: everything in `.env.example` except what a
 * picked database provides, what the plan already asks for as a required
 * secret, and what launchroom sets itself.
 */
export function fillableKeys(
    envKeys: string[],
    provided: string[],
    required: string[],
): string[] {
    const skip = new Set([...provided, ...required, ...SET_BY_LAUNCHROOM]);

    return envKeys.filter((key) => !skip.has(key));
}
