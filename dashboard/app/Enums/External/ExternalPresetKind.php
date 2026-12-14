<?php

declare(strict_types=1);

namespace App\Enums\External;

/**
 * How an external service preset (D162, resources/external-services)
 * turns its values into rows: fixed variables (api), variables plus SMTP
 * rows and a from address (email), a database URL with the engine's part
 * names (database), or keys people name themselves (values).
 */
enum ExternalPresetKind: string
{
    case Api = 'api';
    case Email = 'email';
    case Database = 'database';
    case Values = 'values';
}
