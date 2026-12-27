<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/** How a server learned that a database belongs to another one now (docs/03 §14.8). */
enum TakeoverWay: string
{
    case Dashboard = 'dashboard';
    /** From the claims on the storage, while the dashboard was away. */
    case Storage = 'storage';
}
