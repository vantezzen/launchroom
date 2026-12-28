<?php

declare(strict_types=1);

namespace App\Data\Instance;

use App\Data\Alerts\AlertChannelData;
use App\Data\Alerts\OutageCoverageData;
use App\Data\Mail\MailProviderData;
use Spatie\LaravelData\Data;

/**
 * Get started's alerts step (D181): the team's channels, what email still
 * needs, and who reports an outage of the dashboard itself.
 */
final class OnboardingAlertsData extends Data
{
    public function __construct(
        /** @var list<AlertChannelData> */
        public array $channels = [],
        public bool $canManage = false,
        public bool $mailConfigured = false,
        /** Instance owners set email up inside the step. */
        public bool $canSetUpEmail = false,
        /** @var list<MailProviderData> only while email isn't set up and the user may do it */
        public array $mailProviders = [],
        public string $defaultEmail = '',
        public ?OutageCoverageData $outage = null,
    ) {}
}
