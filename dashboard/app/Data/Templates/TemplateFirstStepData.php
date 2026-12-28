<?php

declare(strict_types=1);

namespace App\Data\Templates;

use Spatie\LaravelData\Data;

/**
 * What a template's app asks for once it runs (D185), such as "Create your
 * admin account": the first row of "Site is live". `open` leads there: a
 * path on the app's address ("/_/"), or `logs` for the service's logs.
 */
final class TemplateFirstStepData extends Data
{
    public const string LOGS = 'logs';

    /** A path on the app's own address; a fragment is allowed, a query or another host isn't. */
    public const string PATH = '~^/(?!/)[A-Za-z0-9._\~/-]{0,120}(?:\#[A-Za-z0-9._\~/-]{1,80})?$~D';

    public const int MAX_TITLE = 60;

    public const int MAX_TEXT = 240;

    public function __construct(
        public string $title,
        public ?string $text = null,
        public ?string $open = null,
    ) {}
}
