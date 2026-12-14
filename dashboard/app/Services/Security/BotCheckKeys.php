<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\DecryptionFailed;
use App\Models\Security\BotCheckKey;
use App\Services\Crypto\SealedColumns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Bot check keys (D158): store, read and reveal. A team's current key is its
 * newest unretired one; the previous one is the newest key retired within
 * the last 7 days, so pass cookies signed before a rotation stay valid.
 * App\Actions\Security\ProvisionBotCheckKeys decides when keys are created,
 * retired and deleted; renders only read.
 */
final readonly class BotCheckKeys
{
    /** How long a retired key still checks pass cookies (the pass lasts 7 days). */
    public const int PREVIOUS_DAYS = 7;

    public function __construct(
        private SealedColumns $sealed,
    ) {}

    /**
     * Stores a new key for the team under a fresh random key id. The caller
     * holds the transaction.
     */
    public function create(int $teamId, #[SensitiveParameter] string $key): BotCheckKey
    {
        for ($attempt = 0; ; $attempt++) {
            $row = new BotCheckKey;
            $row->id = random_int(1, BotCheckKey::MAX_ID);
            $row->team_id = $teamId;
            $row->created_at = now();
            $this->sealed->seal($row, 'ciphertext', base64_encode($key), $this->sealed->newKey($row));

            try {
                // A savepoint inside the caller's transaction, so a collision can be retried.
                DB::transaction(static fn () => $row->save());

                return $row;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4) {
                    throw $e;
                }
            }
        }
    }

    public function current(int $teamId): ?BotCheckKey
    {
        return BotCheckKey::query()
            ->where('team_id', $teamId)
            ->whereNull('retired_at')
            ->latest('created_at')
            ->first();
    }

    public function previous(int $teamId): ?BotCheckKey
    {
        return BotCheckKey::query()
            ->where('team_id', $teamId)
            ->whereNotNull('retired_at')
            ->where('retired_at', '>', now()->subDays(self::PREVIOUS_DAYS))
            ->latest('retired_at')
            ->first();
    }

    /**
     * The key as the IngressSecret carries it: 32 bytes, standard base64.
     *
     * @throws DecryptionFailed
     */
    public function encoded(BotCheckKey $key): string
    {
        $encoded = $this->sealed->reveal($key, 'ciphertext');
        $raw = $encoded === null ? false : base64_decode($encoded, true);

        if ($raw === false || strlen($raw) !== 32) {
            throw DecryptionFailed::malformed();
        }

        return base64_encode($raw);
    }

    /**
     * Secret-free and stable while the keys are unchanged: renders compare
     * fingerprints, not the randomized sealed box.
     */
    public static function fingerprint(BotCheckKey $current, ?BotCheckKey $previous): string
    {
        return hash('sha256', 'bot_check|'.$current->id.'|'.$current->ciphertext.'|'.($previous instanceof BotCheckKey ? $previous->id.'|'.$previous->ciphertext : ''));
    }
}
