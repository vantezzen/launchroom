<?php

declare(strict_types=1);

namespace App\Enums\Transfers;

/** How far a stream is, for both servers (protocol TransferStreamState, D170). */
enum TransferStreamState: string
{
    case Open = 'open';
    case Complete = 'complete';
    case Failed = 'failed';
}
