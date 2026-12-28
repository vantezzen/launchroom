import { grammar } from '@/types/grammar.generated';
import { suggestSecretFor } from './secrets';

export type EnvEntry = {
    key: string;
    value: string;
    line: number;
    secret: boolean;
};

export type EnvNote = { line: number; message: string };

export type EnvFile = {
    entries: EnvEntry[];
    errors: EnvNote[];
    warnings: EnvNote[];
};

/**
 * Mirror of `App\Support\Variables\EnvFileParser` for New project, where a
 * pasted `.env` stays in the page until the project is created. Saved
 * variables are parsed on the server. tests/Fixtures/env-file-vectors.json
 * keeps both equal.
 */
export function parseEnvFile(content: string): EnvFile {
    const lines = content
        .replace(/\r\n?/g, '\n')
        .replace(/^\uFEFF/, '')
        .split('\n');
    const entries = new Map<string, EnvEntry>();
    const errors: EnvNote[] = [];
    const warnings: EnvNote[] = [];

    for (let index = 0; index < lines.length; index++) {
        const line = index + 1;
        let text = lines[index].trimStart();

        if (text === '' || text.startsWith('#')) {
            continue;
        }

        if (text.startsWith('export ')) {
            text = text.slice(7).trimStart();
        }

        const equals = text.indexOf('=');

        if (equals === -1) {
            errors.push({ line, message: 'Expected KEY=value.' });

            continue;
        }

        const key = text.slice(0, equals).trimEnd();
        const rest = text.slice(equals + 1).replace(/^[ \t]+/, '');

        if (!grammar.envName.test(key)) {
            errors.push({
                line,
                message:
                    'Invalid variable name. Use letters, digits and underscores, not starting with a digit.',
            });

            continue;
        }

        let value: string;

        if (['"', "'", '`'].includes(rest[0] ?? '')) {
            const quoted = readQuoted(rest[0], rest.slice(1), lines, index);

            if (quoted === null) {
                errors.push({ line, message: 'Unterminated quoted value.' });

                break;
            }

            if (quoted.trailing !== '' && !quoted.trailing.startsWith('#')) {
                warnings.push({
                    line,
                    message: 'Ignored text after the closing quote.',
                });
            }

            value = quoted.value;
            index += quoted.consumed;
        } else {
            value = rest.replace(/\s#.*$/s, '').trim();
        }

        if (entries.delete(key)) {
            warnings.push({
                line,
                message: `${key} is defined more than once. The last value is used.`,
            });
        }

        entries.set(key, {
            key,
            value,
            line,
            secret: suggestSecretFor(key, value),
        });
    }

    return { entries: [...entries.values()], errors, warnings };
}

function readQuoted(
    quote: string,
    first: string,
    lines: string[],
    index: number,
): { value: string; consumed: number; trailing: string } | null {
    let buffer = first;

    for (let consumed = 0; ; consumed++) {
        const close = closingQuote(buffer, quote);

        if (close !== -1) {
            const raw = buffer.slice(0, close);

            return {
                value: quote === '"' ? unescape(raw) : raw,
                consumed,
                trailing: buffer.slice(close + 1).trim(),
            };
        }

        if (index + consumed + 1 >= lines.length) {
            return null;
        }

        buffer += `\n${lines[index + consumed + 1]}`;
    }
}

function closingQuote(buffer: string, quote: string): number {
    for (let at = 0; at < buffer.length; at++) {
        if (quote === '"' && buffer[at] === '\\') {
            at++;
        } else if (buffer[at] === quote) {
            return at;
        }
    }

    return -1;
}

const ESCAPES: Record<string, string> = { n: '\n', r: '\r', t: '\t' };

function unescape(raw: string): string {
    return raw.replace(/\\(.)/gs, (escaped, char: string) =>
        '"\\$`'.includes(char) ? char : (ESCAPES[char] ?? escaped),
    );
}
