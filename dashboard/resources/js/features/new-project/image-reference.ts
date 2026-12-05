/**
 * Client-side mirror of `App\Support\Images\ImageReference::tryParse` for
 * New project's one field (U04): it takes a Git URL or a Docker image, and
 * this decides which one was typed so the field can say "Deploy the image
 * nginx:alpine". The server parses again; this never decides what runs.
 * tests/Fixtures/image-reference-vectors.json keeps both equal.
 */
export type ImageReference = {
    registry: string;
    repository: string;
    tag: string | null;
    digest: string | null;
    /** `docker.io/library/nginx:alpine`. */
    canonical: string;
};

const COMPONENT = /^[a-z0-9]+(?:(?:\.|_|__|-+)[a-z0-9]+)*$/;
const TAG = /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/;
const DIGEST = /^sha256:[a-f0-9]{64}$/;
const REGISTRY = /^(?:localhost|[a-z0-9-]+(?:\.[a-z0-9-]+)*)(?::[0-9]{1,5})?$/;

/**
 * Registries that only hold images: a reference starting with one of these
 * is an image even without a tag (`ghcr.io/owner/app`).
 */
const IMAGE_REGISTRIES = [
    'docker.io',
    'index.docker.io',
    'registry-1.docker.io',
    'ghcr.io',
    'quay.io',
    'lscr.io',
    'gcr.io',
    'mcr.microsoft.com',
    'public.ecr.aws',
    'registry.gitlab.com',
    'cgr.dev',
    'docker.elastic.co',
];

export function parseImageReference(input: string): ImageReference | null {
    let reference = input;

    if (reference === '' || reference.length > 512 || /\s/.test(reference)) {
        return null;
    }

    let digest: string | null = null;

    if (reference.includes('@')) {
        const at = reference.indexOf('@');
        digest = reference.slice(at + 1);
        reference = reference.slice(0, at);

        if (!DIGEST.test(digest)) {
            return null;
        }
    }

    let tag: string | null = null;
    const lastSlash = reference.lastIndexOf('/');
    const lastColon = reference.lastIndexOf(':');

    if (lastColon !== -1 && (lastSlash === -1 || lastColon > lastSlash)) {
        tag = reference.slice(lastColon + 1);
        reference = reference.slice(0, lastColon);

        if (!TAG.test(tag)) {
            return null;
        }
    }

    const parts = reference.split('/');
    let registry = 'docker.io';

    // The first component is a registry host when it looks like one (docker's rule).
    if (
        parts.length > 1 &&
        (parts[0].includes('.') ||
            parts[0].includes(':') ||
            parts[0] === 'localhost')
    ) {
        registry = (parts.shift() ?? '').toLowerCase();

        if (!REGISTRY.test(registry)) {
            return null;
        }
    }

    if (registry === 'index.docker.io' || registry === 'registry-1.docker.io') {
        registry = 'docker.io';
    }

    if (registry === 'docker.io' && parts.length === 1) {
        parts.unshift('library');
    }

    if (!parts.every((part) => COMPONENT.test(part))) {
        return null;
    }

    const repository = parts.join('/');
    const name = `${registry}/${repository}`;

    return {
        registry,
        repository,
        tag,
        digest,
        canonical: digest
            ? `${name}@${digest}`
            : tag
              ? `${name}:${tag}`
              : `${name}:latest`,
    };
}

/**
 * What the New project field holds: a Docker image, a Git repository, or
 * nothing yet. An address (`https://…`, `git@…`) is always a repository; a
 * reference without a host (`nginx`, `owner/app`), on a registry that only
 * holds images (`ghcr.io/…`), or with a tag or digest is an image; anything
 * else with a host (`github.com/owner/app`) is a repository.
 */
export function startKind(input: string): 'image' | 'repository' | null {
    const value = input.trim();

    if (value === '') {
        return null;
    }

    if (/^(https?:\/\/|ssh:\/\/|git@|git:\/\/)/i.test(value)) {
        return 'repository';
    }

    const parsed = parseImageReference(value);

    if (!parsed) {
        return 'repository';
    }

    const first = value.split('/')[0].toLowerCase();
    const hasHost =
        value.includes('/') &&
        (first.includes('.') || first.includes(':') || first === 'localhost');

    if (
        !hasHost ||
        IMAGE_REGISTRIES.includes(first) ||
        parsed.tag !== null ||
        parsed.digest !== null
    ) {
        return 'image';
    }

    return 'repository';
}

/**
 * Whether to read the registry after a pause while typing: only once the
 * reference looks finished (a tag, a digest, an owner or a registry), so
 * typing `github` on the way to `github.com/…` doesn't ask Docker Hub.
 */
export function looksComplete(input: string): boolean {
    const value = input.trim();
    const parsed = parseImageReference(value);

    return (
        parsed !== null &&
        (parsed.tag !== null || parsed.digest !== null || value.includes('/'))
    );
}

/** The name people know an image by: `nginx:alpine`, `umami-software/umami`. */
export function shortImageName(reference: ImageReference): string {
    const repository =
        reference.registry === 'docker.io'
            ? reference.repository.replace(/^library\//, '')
            : `${reference.registry}/${reference.repository}`;

    return reference.digest
        ? `${repository}@${reference.digest.slice(0, 19)}`
        : reference.tag
          ? `${repository}:${reference.tag}`
          : repository;
}
