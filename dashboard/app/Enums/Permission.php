<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Team-level permissions (docs/09 R9). Policies ask
 * {@see TeamRole::can()} for one of these; they never compare roles directly.
 */
enum Permission: string
{
    /** Instance settings, delete team, transfer ownership. */
    case ManageTeam = 'team.manage';

    /** Add/remove servers; mesh, registry and GitHub App settings. */
    case ManageServers = 'servers.manage';

    /** Invite members and change roles (never above the actor's own role). */
    case ManageMembers = 'members.manage';

    /** Create/delete projects, apps and databases. */
    case ManageProjects = 'projects.manage';

    /**
     * Import projects from another platform (D134, docs/09 R50): connecting
     * a source hands launchroom a token that reads every secret there, so
     * only roles with projects.manage and secrets.reveal have it.
     */
    case ImportProjects = 'projects.import';

    /** Deploy, roll back, restart. */
    case Deploy = 'deployments.create';

    /** Edit variables (write). */
    case WriteVariables = 'variables.write';

    /** Reveal secret values, production's included. */
    case RevealSecrets = 'secrets.reveal';

    /**
     * Reveal secret values outside production (D182, docs/09 R9). A
     * permission of its own, so a check for `secrets.reveal` never passes
     * with it; what counts as production's is ProductionSecretMarks.
     */
    case RevealNonProductionSecrets = 'secrets.reveal_non_production';

    /** Console: a shell inside a service's container (docs/03 §11, docs/09 R33). */
    case ExecContainers = 'containers.exec';

    /** Data tab: browse a managed database and run statements (docs/03 §11, docs/09 R33). */
    case QueryDatabases = 'databases.query';

    /** Expose databases publicly, relax container hardening. */
    case ManageExposure = 'exposure.manage';

    /** View logs, status and metrics. */
    case View = 'resources.view';

    /** Backup destinations and schedules, restore into a service, download dumps (docs/14). */
    case ManageBackups = 'backups.manage';

    /** Notification channels and alert rules (docs/15 §3.7). */
    case ManageAlerts = 'alerts.manage';

    /**
     * Permissions an owner or admin may grant to an individual developer on
     * top of their role (`team_user.permissions`, docs/09 R9, R33).
     *
     * @return list<self>
     */
    public static function grantable(): array
    {
        return [self::ExecContainers, self::QueryDatabases, self::RevealNonProductionSecrets];
    }

    public function isGrantable(): bool
    {
        return in_array($this, self::grantable(), true);
    }
}
