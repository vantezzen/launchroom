<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * How the planner knows one source item uses another (docs/25 §3.3),
 * strongest first. Every link carries its evidence sentence.
 */
enum LinkKind: string
{
    /** The source says so: a reference variable, a declared dependency. */
    case Explicit = 'explicit';
    /** A variable value names the target's hostname. */
    case Hostname = 'hostname';
    /** A variable value uses the target's user and password at another address (an IP, a public proxy). */
    case Credentials = 'credentials';
}
