<?php

declare(strict_types=1);

namespace App\Data\Projects;

use App\Data\Services\ScheduleSettings;
use App\Enums\ServiceKind;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * A worker or cron job to create with an app, suggested by its plan or
 * added on the page. It runs the app's image with this command (argv, never
 * a shell string).
 */
final class ImportProcessData extends Data
{
    /**
     * @param  list<string>  $command
     */
    public function __construct(
        #[Min(1), Max(63)]
        public string $name,
        public array $command,
        #[In([ServiceKind::Worker->value, ServiceKind::Cron->value])]
        public ServiceKind $kind = ServiceKind::Worker,
        /** Crons: when it runs (D185); null runs the command continuously. */
        public ?ScheduleSettings $schedule = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(ValidationContext $context): array
    {
        // A rule naming the sibling field would look for `kind` at the top of the request.
        $isCron = is_array($context->payload) && ($context->payload['kind'] ?? null) === ServiceKind::Cron->value;

        return [
            'command' => ['required', 'array', 'list', 'min:1', 'max:64'],
            'command.*' => ['string', 'max:4096'],
            'schedule' => $isCron ? ['nullable'] : ['prohibited'],
        ];
    }
}
