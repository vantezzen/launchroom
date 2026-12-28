/**
 * Which variables start as secrets, for saved variables and for New
 * project's draft. Mirrors `App\Enums\VariableType::suggestFor` and
 * `EnvFileParser::suggestType`; tests/Fixtures/secret-key-vectors.json and
 * env-file-vectors.json keep both equal.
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

/** `EnvFileParser::SECRET_VALUE_PATTERNS`. */
const SECRET_VALUES = [
    /-----BEGIN [A-Z ]*PRIVATE KEY-----/,
    /^(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10,}$/,
    /^gh[pousr]_[A-Za-z0-9]{30,}$/,
    /^github_pat_[A-Za-z0-9_]{30,}$/,
    /^xox[abpr]-[A-Za-z0-9-]{10,}$/,
    /^AKIA[0-9A-Z]{16}$/,
    /^[a-z][a-z0-9+.-]*:\/\/[^/\s:@]*:[^/\s@]+@/i,
];

/** Whether the browser build inlines the key, so anyone can read it. */
export function isBrowserInlined(key: string): boolean {
    const upper = key.toUpperCase();

    return (
        !RUNTIME_ONLY.some((prefix) => upper.startsWith(prefix)) &&
        BROWSER_INLINED.some((prefix) => upper.startsWith(prefix))
    );
}

/**
 * `*_KEY`, `*_SECRET`, `*_TOKEN`, `*_DSN` and anything with PASSWORD start
 * as secrets; keys the browser build inlines never do.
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

/** By name, or by a value that is certainly a credential. */
export function suggestSecretFor(key: string, value: string): boolean {
    return (
        !isBrowserInlined(key) &&
        (suggestSecret(key) ||
            SECRET_VALUES.some((pattern) => pattern.test(value)))
    );
}
