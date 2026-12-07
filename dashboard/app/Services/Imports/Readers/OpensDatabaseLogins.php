<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers;

use App\Exceptions\Imports\SourceReaderFailed;
use App\Support\Imports\SourceConnection;

/**
 * A reader whose platform hands out database logins that expire (Supabase's
 * temporary login role, docs/25 §2.4). The run asks for a fresh one right
 * before each copy instead of using the one discovery read.
 */
interface OpensDatabaseLogins
{
    /**
     * A connection URL with a login that works now, for the database with
     * this inventory ref.
     *
     * @throws SourceReaderFailed
     */
    public function openDatabaseLogin(SourceConnection $connection, string $databaseRef): string;
}
