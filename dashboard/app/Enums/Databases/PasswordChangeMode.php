<?php

declare(strict_types=1);

namespace App\Enums\Databases;

/**
 * What an engine knows about passwords while one is changed (D180, docs/14
 * §20). It decides the order of the restarts and what the dialog says.
 */
enum PasswordChangeMode: string
{
    /** One password: apps can't open new connections until they restarted. */
    case Single = 'single';
    /** Both work until launchroom drops the old one. */
    case Both = 'both';
    /** Both work until the database restarts. */
    case BothUntilRestart = 'both_until_restart';
    /** The password is only read at start: the database restarts first. */
    case AtStart = 'at_start';

    /** The server changes it in the running database. */
    public function changesWhileRunning(): bool
    {
        return $this !== self::AtStart;
    }

    public function keepsBoth(): bool
    {
        return $this === self::Both || $this === self::BothUntilRestart;
    }
}
