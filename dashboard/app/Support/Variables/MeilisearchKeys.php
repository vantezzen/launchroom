<?php

declare(strict_types=1);

namespace App\Support\Variables;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The API keys of a managed Meilisearch (D161). Meilisearch derives a key
 * from the master key and the key's uid: the hex HMAC-SHA256 of the
 * lowercase uid, keyed with the master key. launchroom gives its two keys
 * fixed uids, so the dashboard knows their values without asking the
 * server (`${{ meilisearch_key("search", MEILI_MASTER_KEY) }}`), each
 * environment's keys differ because its master key does, and launchroomd
 * creates the keys under those uids once the container runs. The uids are
 * part of the protocol (protocol/fixtures/v1/node-state.meilisearch.json).
 */
final class MeilisearchKeys
{
    /** search: the search action on every index; admin: every action. */
    public const array ACCESS = ['search', 'admin'];

    private const array UIDS = [
        'search' => '6c61756e-6368-4000-8000-000000000001',
        'admin' => '6c61756e-6368-4000-8000-000000000002',
    ];

    public static function uid(string $access): string
    {
        return self::UIDS[$access] ?? throw new InvalidArgumentException('meilisearch_key() takes "search" or "admin".');
    }

    /**
     * The key Meilisearch serves for $access under $masterKey.
     *
     * @throws InvalidArgumentException
     */
    public static function key(string $access, #[SensitiveParameter] string $masterKey): string
    {
        if (strlen($masterKey) < 16) {
            throw new InvalidArgumentException('meilisearch_key() needs a master key of at least 16 bytes, as Meilisearch does.');
        }

        return hash_hmac('sha256', self::uid($access), $masterKey);
    }
}
