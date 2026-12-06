<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Support\Cron\CronGrammar;
use Closure;
use Spatie\LaravelData\Data;

/**
 * When a cron service runs (`DeploySettings.schedule`): a 5-field cron
 * expression read in an IANA time zone. launchroomd starts the job's
 * container at every due minute (`WorkloadSpec.schedule`, docs/04 §1).
 * A macro such as `@daily` is stored expanded (D131). `timeoutSeconds`
 * stops a run still going after that long (60 s to 24 h, launchroomd
 * checks once a minute; null: no limit). `request` makes it a request-path
 * cron (D139): at every due minute launchroomd requests a path on the
 * parent app instead of running the command (1 h timeout when none).
 */
final class ScheduleSettings extends Data
{
    public const int MIN_TIMEOUT_SECONDS = 60;

    public const int MAX_TIMEOUT_SECONDS = 86_400;

    /** The timeout a request-path cron's request gets without its own (D139). */
    public const int DEFAULT_REQUEST_TIMEOUT_SECONDS = 3600;

    public function __construct(
        public string $cron,
        public string $timeZone = 'UTC',
        public ?int $timeoutSeconds = null,
        public ?CronRequest $request = null,
    ) {}

    /**
     * A macro is stored as its five fields.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        if (is_string($properties['cron'] ?? null)) {
            $properties['cron'] = CronGrammar::expand($properties['cron']);
        }

        return $properties;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'cron' => ['required', 'string', 'max:'.CronGrammar::MAX_LENGTH, static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = CronGrammar::error(CronGrammar::expand($value))) !== null) {
                    $fail($problem);
                }
            }],
            'timeZone' => ['required', 'string', 'max:64', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = CronGrammar::timeZoneError($value)) !== null) {
                    $fail($problem);
                }
            }],
            'timeoutSeconds' => ['nullable', 'integer', 'min:'.self::MIN_TIMEOUT_SECONDS, 'max:'.self::MAX_TIMEOUT_SECONDS],
            'request' => ['nullable', 'array'],
        ];
    }
}
