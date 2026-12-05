<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Data;

/**
 * The one-time "Welcome to <team>" card on Projects (U26) for a member who
 * joined through an invitation: their role in words and where to start,
 * only what the role allows.
 */
final class TeamWelcomeData extends Data
{
    public function __construct(
        public string $teamName,
        /** "Mara added you as a developer. You deploy and edit projects." */
        public string $line,
        public bool $canCreateProject,
        /** The team's most recently active project, to open first. */
        public ?string $projectName,
        public ?string $projectHref,
    ) {}
}
