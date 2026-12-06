<?php

declare(strict_types=1);

namespace App\Contracts\Imports;

use App\Data\Imports\SourceGit;

/**
 * Files of a source app's repository, read through the importing team's
 * git connections (docs/25 §2.3): hosted readers use it for config the
 * platform's API doesn't hand out (`vercel.json`, `netlify.toml`,
 * `_redirects`, `_headers`). Null when the team's connections don't reach
 * the repository, the file doesn't exist or can't be read; never throws.
 */
interface RepositoryFiles
{
    /** The file at `path` (relative to the repository root) on the app's branch. */
    public function read(SourceGit $git, string $path): ?string;
}
