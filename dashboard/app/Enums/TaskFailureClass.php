<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a build, plan or point-in-time restore task failed (protocol FailureClass, Go
 * `state.FailureClass`, docs/04 §6).
 */
enum TaskFailureClass: string
{
    case PlanError = 'plan_error';
    case BuildError = 'build_error';
    case Transient = 'transient';
    case CloneError = 'clone_error';
    case ConfigError = 'config_error';
    case Timeout = 'timeout';
    case InternalError = 'internal_error';
    /** What a point-in-time restore needs isn't in the archive or can't be replayed (docs/14 §9.14). */
    case ArchiveUnusable = 'archive_unusable';

    public function deploymentClass(): DeploymentFailureClass
    {
        return match ($this) {
            self::PlanError => DeploymentFailureClass::PlanError,
            self::BuildError => DeploymentFailureClass::BuildError,
            self::Transient, self::InternalError, self::ArchiveUnusable => DeploymentFailureClass::Transient,
            self::CloneError, self::ConfigError => DeploymentFailureClass::ConfigError,
            self::Timeout => DeploymentFailureClass::BuildTimeout,
        };
    }

    /** Why launchroom couldn't tell how to build an app, for the person adding it. */
    public function detectionProblem(): string
    {
        return match ($this) {
            self::PlanError, self::BuildError => 'launchroom doesn’t recognize an app in this folder. Set the folder or the commands in Build settings, or add a Dockerfile.',
            self::CloneError => 'The server couldn’t clone the repository. Check that it and the branch still exist, then retry.',
            self::ConfigError => 'The folder or the build settings don’t match the repository. Change them in Build settings, then retry.',
            self::Timeout => 'Reading the repository took too long. Retry in a moment.',
            self::Transient, self::InternalError, self::ArchiveUnusable => 'The server couldn’t read the repository this time. Retry in a moment.',
        };
    }

    public function retryable(): bool
    {
        return $this === self::Transient;
    }
}
