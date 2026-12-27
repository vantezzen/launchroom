<?php

declare(strict_types=1);

namespace App\Enums\Moves;

/** What a server move takes to the other server (D170, docs/14 §13.8). */
enum ServerMoveScope: string
{
    /** Everything on the server; the server itself is retired at the end. */
    case Server = 'server';
    /** A disk with every service on it: the user attaches it to the other server. */
    case Storage = 'storage';
    /** One service whose data is on storage both servers see. */
    case Service = 'service';
}
