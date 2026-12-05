<?php

declare(strict_types=1);

use App\Data\Services\ScheduleSettings;
use App\Support\Cron\CronGrammar;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProtocolSchemas;

/*
| The cron grammar is launchroomd's (daemon/internal/cronexpr): the shared
| vectors (protocol/fixtures/cron.json, read by the Go and TS tests too) are
| accepted and refused on both sides, so a schedule the dashboard saves is
| never refused by a server.
*/

function cronVectors(): array
{
    return json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/cron.json'), true, flags: JSON_THROW_ON_ERROR);
}

test('the grammar accepts what launchroomd runs', function (): void {
    foreach (cronVectors()['accept'] as $cron) {
        expect(CronGrammar::error($cron))->toBeNull($cron);
    }
});

test('the grammar refuses what launchroomd refuses', function (): void {
    foreach (cronVectors()['refuse'] as $cron) {
        expect(CronGrammar::error($cron))->toBeString($cron);
    }
});

test('time zones are IANA names', function (): void {
    foreach (cronVectors()['timeZones']['valid'] as $zone) {
        expect(CronGrammar::timeZoneError($zone))->toBeNull($zone);
    }

    foreach (cronVectors()['timeZones']['invalid'] as $zone) {
        expect(CronGrammar::timeZoneError($zone))->toBeString($zone);
    }
});

test('macros expand to the five fields launchroomd runs (D131)', function (): void {
    $macros = cronVectors()['macros'];
    expect($macros)->toHaveCount(count(CronGrammar::MACROS));

    foreach ($macros as $vector) {
        expect(CronGrammar::expand($vector['macro']))->toBe($vector['cron'])
            ->and(CronGrammar::expand(' '.strtoupper($vector['macro']).' '))->toBe($vector['cron'])
            ->and(CronGrammar::error($vector['cron']))->toBeNull()
            // The wire grammar itself still refuses the macro.
            ->and(CronGrammar::error($vector['macro']))->toBeString();
    }

    expect(CronGrammar::expand('*/5 * * * *'))->toBe('*/5 * * * *')
        ->and(CronGrammar::error('@reboot'))->toContain('@daily');
});

test('schedule settings store macros expanded and bound the timeout', function (): void {
    $settings = ScheduleSettings::from(['cron' => '@hourly', 'timeZone' => 'UTC', 'timeoutSeconds' => 600]);
    expect($settings->cron)->toBe('0 * * * *')->and($settings->timeoutSeconds)->toBe(600);

    foreach ([59, 86_401] as $timeout) {
        expect(fn (): ScheduleSettings => ScheduleSettings::validateAndCreate(['cron' => '@daily', 'timeZone' => 'UTC', 'timeoutSeconds' => $timeout]))
            ->toThrow(ValidationException::class);
    }

    expect(ScheduleSettings::validateAndCreate(['cron' => '@daily', 'timeZone' => 'UTC'])->cron)->toBe('0 0 * * *');
});
