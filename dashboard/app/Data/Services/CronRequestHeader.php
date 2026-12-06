<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Support\Cron\CronRequestRules;
use Spatie\LaravelData\Data;

/**
 * One fixed header a request-path cron sends (D139). `value` may name the
 * cron's variables as `${NAME}` (`Bearer ${CRON_SECRET}`); they are filled
 * in when the server's desired state is rendered and sealed to the server,
 * so a secret never travels or rests in the clear. Put secrets in
 * variables, not in the value itself. Checked by
 * {@see CronRequestRules}.
 */
final class CronRequestHeader extends Data
{
    public function __construct(
        public string $name,
        public string $value,
    ) {}
}
