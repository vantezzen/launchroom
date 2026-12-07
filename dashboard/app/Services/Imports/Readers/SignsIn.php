<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers;

use App\Exceptions\Imports\SourceReaderFailed;
use App\Support\Imports\SourceConnection;
use SensitiveParameter;

/**
 * A reader whose platform has no API tokens, only a dashboard login
 * (CapRover, docs/25 §2.4). Connecting signs in once with what the user
 * typed (the connection's token is the password, `$code` a two-factor
 * code) and launchroom keeps only the session it gets back: the password
 * and the code are never stored. Verify and discovery then run with that
 * session as the connection's token.
 */
interface SignsIn
{
    /**
     * Signs in and returns the session credential to store in place of
     * the password.
     *
     * @throws SourceReaderFailed
     */
    public function signIn(SourceConnection $connection, #[SensitiveParameter] ?string $code = null): string;
}
