<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every `curl … | sh` command the dashboard shows. The environment and flags
 * are the contract of deploy/install/install.sh, deploy/install/server.sh
 * and deploy/install/cli.sh.
 *
 * The installers of launchroom and of a Linux server run as root (D116):
 * they set up Docker and the host. The commands say so with sudo, so the
 * default user of a fresh VPS (ubuntu, debian) can paste them as they are.
 * A Mac runs the server installer as its user (Docker belongs to that
 * user there), and the CLI installs into the user's home.
 */
final class InstallCommands
{
    /** The control-plane installer with `--version`, `--move`, `--restore` … (docs/11 §2). */
    public static function controlPlane(string ...$flags): string
    {
        return 'curl -fsSL '.config()->string('launchroom.install.installer_url').' | sudo sh'.($flags === [] ? '' : ' -s -- '.implode(' ', $flags));
    }

    /**
     * The server installer (docs/11 §3, docs/03 §3). `env` passes the
     * variables through sudo, which resets the environment.
     */
    public static function server(string $controlPlaneUrl, #[\SensitiveParameter] string $joinToken, string $controlPlaneKey): string
    {
        return "curl -fsSL {$controlPlaneUrl}/install/server.sh | sudo env ".self::serverVariables($controlPlaneUrl, $joinToken, $controlPlaneKey).' sh';
    }

    /** The server installer on a Mac (docs/11 §3.3): without sudo. */
    public static function serverOnMac(string $controlPlaneUrl, #[\SensitiveParameter] string $joinToken, string $controlPlaneKey): string
    {
        return "curl -fsSL {$controlPlaneUrl}/install/server.sh | env ".self::serverVariables($controlPlaneUrl, $joinToken, $controlPlaneKey).' sh';
    }

    /**
     * The server installer once more on a server that already joined
     * (docs/11 §3): the served script carries the dashboard's address and
     * key, the server keeps its identity, so it needs no join token. It
     * updates and restarts the server program and redoes the host setup.
     */
    public static function serverAgain(string $controlPlaneUrl, bool $mac = false): string
    {
        return "curl -fsSL {$controlPlaneUrl}/install/server.sh | ".($mac ? 'sh' : 'sudo sh');
    }

    /**
     * Allows an import to read the other containers on a server for 7 days
     * (D143): the control-plane server's helper, or the server installer
     * once more with the switch on another server.
     */
    public static function hostInspection(bool $controlPlane, string $controlPlaneUrl): string
    {
        return $controlPlane
            ? 'sudo ./launchroom host-inspection on'
            : "curl -fsSL {$controlPlaneUrl}/install/server.sh | sudo env LR_HOST_INSPECTION=on sh";
    }

    /** The CLI installer (docs/16 §2): into ~/.local/bin, no sudo. */
    public static function cli(): string
    {
        return 'curl -fsSL '.config()->string('launchroom.install.cli_installer_url').' | sh';
    }

    private static function serverVariables(string $controlPlaneUrl, #[\SensitiveParameter] string $joinToken, string $controlPlaneKey): string
    {
        return "LR_JOIN_TOKEN={$joinToken} LR_CP_KEY={$controlPlaneKey} LR_CONTROL_PLANE_URL={$controlPlaneUrl}";
    }
}
