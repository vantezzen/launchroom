<?php

declare(strict_types=1);

namespace App\Enums\Databases;

/**
 * Where the restart of one service of a password change is (D180).
 */
enum PasswordRestartState: string
{
    case Waiting = 'waiting';
    case Restarting = 'restarting';
    case Done = 'done';
    case Failed = 'failed';
}
