<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A part of launchroom itself that uses CPU and memory on a server
 * (protocol SystemComponent, D169). In "Services" each has a name
 * people know from the dashboard, not the program's.
 */
enum SystemComponent: string
{
    case WebTraffic = 'web_traffic';
    case Builds = 'builds';
    case PrivateNetwork = 'private_network';
    case Registry = 'registry';
    case Dashboard = 'dashboard';
    case DashboardDatabase = 'dashboard_database';
    case DashboardCache = 'dashboard_cache';
    case Server = 'server';
    case Tasks = 'tasks';

    public function label(): string
    {
        return match ($this) {
            self::WebTraffic => 'Web traffic',
            self::Builds => 'Builds',
            self::PrivateNetwork => 'Private network',
            self::Registry => 'Image registry',
            self::Dashboard => 'Dashboard',
            self::DashboardDatabase => 'Dashboard’s database',
            self::DashboardCache => 'Dashboard’s cache',
            self::Server => 'launchroom on this server',
            self::Tasks => 'Commands and backups',
        };
    }

    /** What makes it busy. */
    public function detail(): string
    {
        return match ($this) {
            self::WebTraffic => 'Answers requests to your domains and compresses responses (Caddy). Rises with traffic.',
            self::Builds => 'Building new versions of your services',
            self::PrivateNetwork => 'Connects your servers with each other',
            self::Registry => 'Stores the images of your services',
            self::Dashboard => 'This website and its background work',
            self::DashboardDatabase => 'launchroom’s own data, not one of your databases',
            self::DashboardCache => 'Queue and cache of the dashboard',
            self::Server => 'Starts containers, checks their health and measures usage',
            self::Tasks => 'Short jobs such as commands, backups and file access',
        };
    }
}
