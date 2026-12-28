<?php

declare(strict_types=1);

namespace App\Enums\Databases;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Lifecycle of a password change of a managed database (D180, docs/14 §20):
 *
 *     changing → restarting → finishing → succeeded | put_back
 *         │  └──────┴──────────┴──→ attention → changing
 *         └──→ failed      (nothing changed)
 *
 * - changing: the server sets the password in the engine;
 * - restarting: the variable has it; the apps that use it restart, then the
 *   database;
 * - finishing: the other password is dropped, on engines that knew both;
 * - attention: a step failed. Someone tries again or puts the old password
 *   back; both go through changing;
 * - put_back: ended with the old password.
 */
enum DatabasePasswordStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Changing = 'changing';
    case Restarting = 'restarting';
    case Finishing = 'finishing';
    case Attention = 'attention';
    case Succeeded = 'succeeded';
    case PutBack = 'put_back';
    case Failed = 'failed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Changing => [self::Restarting, self::Attention, self::Failed],
            self::Restarting => [self::Changing, self::Finishing, self::Attention, self::Succeeded, self::PutBack],
            self::Finishing => [self::Attention, self::Succeeded, self::PutBack],
            self::Attention => [self::Changing],
            self::Succeeded, self::PutBack, self::Failed => [],
        };
    }

    /**
     * Statuses that move on without anyone acting.
     *
     * @return list<string>
     */
    public static function working(): array
    {
        return [self::Changing->value, self::Restarting->value, self::Finishing->value];
    }

    /**
     * Statuses that keep other work on the database's data from starting (the
     * partial unique index `database_password_runs_one_open`).
     *
     * @return list<string>
     */
    public static function open(): array
    {
        return [self::Changing->value, self::Restarting->value, self::Finishing->value, self::Attention->value];
    }
}
