<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What the plan does with one source service or database (the Choose and
 * Review steps, docs/25 §6).
 */
enum PlannedServiceStatus: string
{
    /** Imported as planned. */
    case Ready = 'ready';
    /** Imported once a Needs-you question is answered. */
    case NeedsYou = 'needs_you';
    /** Can't be imported (the reason says why). */
    case CantImport = 'cant_import';
    /** The user left it out, or it belongs to a project that isn't chosen. */
    case LeftOut = 'left_out';
    /** An earlier import created it (`services.imported_from`), so it is left out unless imported again. */
    case AlreadyImported = 'already_imported';

    public function isImported(): bool
    {
        return $this === self::Ready || $this === self::NeedsYou;
    }
}
