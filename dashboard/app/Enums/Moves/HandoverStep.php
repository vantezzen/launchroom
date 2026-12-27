<?php

declare(strict_types=1);

namespace App\Enums\Moves;

/** Where data that changes its server without a copy stands (D170, docs/14 §13.8). */
enum HandoverStep: string
{
    /** Nothing to do until a server or a person does something. */
    case Waiting = 'waiting';
    /** Something changed: look again. */
    case Changed = 'changed';
    /** The records name the target now, so its services can start there. */
    case Switched = 'switched';
    /** After a cancel: the source has the data again. */
    case GivenBack = 'given_back';
}
