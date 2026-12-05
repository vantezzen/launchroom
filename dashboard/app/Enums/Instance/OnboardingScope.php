<?php

declare(strict_types=1);

namespace App\Enums\Instance;

/**
 * Whose Get started this is (U06): the instance owner's (every step, the
 * platform domain and launchroom's own recovery kit included, stored in
 * `instance_settings.onboarding`) or a team owner's who may add servers
 * (the team's own servers, first app, GitHub and backups, stored per team).
 */
enum OnboardingScope: string
{
    case Instance = 'instance';
    case Team = 'team';
}
