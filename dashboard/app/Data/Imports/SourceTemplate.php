<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A source service that becomes one of launchroom's built-in templates
 * (docs/25 §2.4): a Supabase project becomes the Supabase template. The
 * template is compiled as it ships; `variables` set or replace values of
 * its services (the source's settings, kept keys), and `data` says how the
 * template's database gets the source's data.
 */
final class SourceTemplate extends Data
{
    /**
     * @param  list<SourceTemplateVariable>  $variables
     * @param  list<string>  $notes  what the reader carried over and how, one sentence each (no values)
     */
    public function __construct(
        /** The built-in template's id (`supabase`). */
        public string $id,
        public array $variables = [],
        /** The template service (its key in the template) that holds the database. */
        public ?string $database = null,
        /** How the source's data is read; null: the template starts empty. */
        public ?DataAccess $data = null,
        /** The `db_import` restore profile for the data (`supabase`). */
        public ?string $profile = null,
        public ?int $dataBytes = null,
        /** The source database's version, for the notes. */
        public ?string $dataVersion = null,
        public array $notes = [],
    ) {}
}
