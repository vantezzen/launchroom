<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers;

use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Support\Imports\SealedValues;

/**
 * A reader whose platform keeps part of the setup in the repository
 * (Heroku's Procfile, app.json and heroku.yml, Render's render.yaml,
 * Vercel's vercel.json, Netlify's netlify.toml, `_redirects`, `_headers`)
 * (docs/25 §2.2). launchroom reads those files through the team's git
 * connections (App\Services\Imports\ImportRepositoryFiles): during
 * discovery for repositories the source names and the team reaches, and
 * when the user picks the repository of a service. The reader then adds
 * what they say to the inventory; values go into the vault like
 * everything it reads.
 */
interface ReadsRepositoryFiles
{
    /**
     * The files to read for this service, relative to the repository root
     * ([] when the service has nothing there).
     *
     * @return list<string>
     */
    public function repositoryFiles(SourceService $service): array;

    /**
     * Adds what the files say to the inventory, for the service $serviceRef
     * and the services built from the same code. Files that don't exist
     * are missing from $files. Pure apart from sealing values into $values.
     *
     * @param  array<string, string>  $files  path => content
     */
    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void;
}
