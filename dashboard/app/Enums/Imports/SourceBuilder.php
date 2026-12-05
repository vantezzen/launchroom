<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * How the source builds an app. Dockerfile and static builds carry over;
 * Railpack and Nixpacks become launchroom's detection; buildpacks have no
 * launchroom equivalent and fall back to detection with a note.
 */
enum SourceBuilder: string
{
    case Auto = 'auto';
    case Dockerfile = 'dockerfile';
    case Railpack = 'railpack';
    case Nixpacks = 'nixpacks';
    case StaticFiles = 'static';
    case Buildpacks = 'buildpacks';
}
