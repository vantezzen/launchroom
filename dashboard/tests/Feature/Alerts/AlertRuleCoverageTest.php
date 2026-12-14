<?php

declare(strict_types=1);

use App\Enums\Alerts\AlertRule;
use App\Models\Alerts\Alert;
use App\Queries\OpenAlerts;
use App\Queries\TeamActivity;

/*
| Every alert rule has a chip label (OpenAlerts) and a feed icon
| (TeamActivity): a new rule without them would throw on the first page
| that lists such an alert (BucketCopy, D160, did).
*/

test('every alert rule has a chip label and an activity topic', function (AlertRule $rule): void {
    $alert = new Alert;
    $alert->forceFill(['rule' => $rule, 'kind' => null, 'value' => null, 'subject_key' => 'service:sin_x']);
    $topic = new ReflectionMethod(TeamActivity::class, 'topic');

    expect(OpenAlerts::label($alert))->not->toBe('')
        ->and($topic->invoke(resolve(TeamActivity::class), $rule))->not->toBe('');
})->with(AlertRule::cases());
