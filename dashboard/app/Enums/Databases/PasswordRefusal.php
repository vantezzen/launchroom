<?php

declare(strict_types=1);

namespace App\Enums\Databases;

/**
 * Why a server didn't change a database's password (protocol
 * DBPasswordRefusal, D180). Nothing changed then.
 */
enum PasswordRefusal: string
{
    case LoginRefused = 'login_refused';
    case RootRefused = 'root_refused';
}
