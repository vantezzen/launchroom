<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Pages of a service's Settings tab
 * (`/s/{service}/settings/{section}`, docs/08 §16), in display order.
 */
enum ServiceSettingsSection: string
{
    case General = 'general';
    case Source = 'source';
    /** A panel tab since D121: this page redirects there (`/s/{service}/variables`). */
    case Variables = 'variables';
    case Build = 'build';
    case Deploy = 'deploy';
    /** Lasting environments' App and Image services with a domain (docs/24 §13.1). */
    case Hibernation = 'hibernation';
    case Schedule = 'schedule';
    case Domains = 'domains';
    case Networking = 'networking';
    case Firewall = 'firewall';
    case Scaling = 'scaling';
    case Volumes = 'volumes';
    /** Databases and services with volumes only. */
    case Backups = 'backups';
    /** Managed Postgres, with the Data tab's permission (D169). */
    case Maintenance = 'maintenance';
    case Advanced = 'advanced';
    case Danger = 'danger';

    /**
     * A former panel tab that is a settings page now (D69): its old links
     * (`/s/{service}/backups`, `?tab=backups`) redirect here. Variables went
     * the other way (D121): `/settings/variables` redirects to its tab.
     *
     * @return list<self>
     */
    public static function formerTabs(): array
    {
        return [self::Backups];
    }
}
