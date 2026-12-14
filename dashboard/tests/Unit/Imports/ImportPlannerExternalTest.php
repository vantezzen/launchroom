<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\PlannedProject;
use App\Enums\ConnectionStyle;
use App\Enums\External\ExternalPreviewValues;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\ServiceKind;
use App\Support\Blueprints\BlueprintValidator;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlanMaterializer;
use App\Support\Imports\PlanResult;
use Tests\Support\ImportInventories;

/*
| Things a project keeps using where they are (D159): a managed database at
| a provider and an email provider become external service nodes, not
| loose variables. Production's values; previews leave them out.
*/

function exPlan(ImportInventories $source, array $projects): PlanResult
{
    return ImportPlanner::plan(ImportInventories::inventory(ImportSourceKind::Railway, $projects), $source->values, new ImportChoices, ImportInventories::context());
}

/** @return array<string, string> */
function exVariables(PlanResult $result, PlannedProject $project, string $key): array
{
    $values = [];

    foreach (PlanMaterializer::blueprint($project, $result->values)->service($key)?->variables ?? [] as $variable) {
        $values[$variable->key] = $variable->value;
    }

    return $values;
}

test('a database at a provider becomes an external service the app connects to', function (): void {
    $source = new ImportInventories;
    $neon = 'postgresql://shop:neon-secret-pw@ep-cool-river-123.eu-central-1.aws.neon.tech/shop?sslmode=require';
    $result = exPlan($source, [
        ImportInventories::project('prj-shop', 'Shop', services: [
            $source->app('app-web', 'web', $source->variables(['DATABASE_URL' => $neon, 'APP_KEY' => 'k'])),
            $source->app('app-worker', 'jobs', $source->variables(['DATABASE_URL' => $neon]), repository: 'octo/jobs'),
        ]),
    ]);
    $project = $result->plan->projects[0];
    $external = array_values(array_filter($project->blueprint->services, static fn (BlueprintService $service): bool => $service->kind === ServiceKind::External));

    // One node for the one database, whoever uses it.
    expect($external)->toHaveCount(1)
        ->and($external[0]->key)->toBe('database')
        ->and($external[0]->external?->preset)->toBe('neon')
        ->and($external[0]->external?->previews)->toBe(ExternalPreviewValues::None)
        ->and(BlueprintValidator::errors($project->blueprint))->toBe([]);

    // The node holds the URL and its parts; the apps reference it and connect.
    $node = exVariables($result, $project, 'database');
    expect($node['DATABASE_URL'])->toBe($neon)
        ->and($node['PGHOST'])->toBe('ep-cool-river-123.eu-central-1.aws.neon.tech')
        ->and($node['PGPASSWORD'])->toBe('neon-secret-pw')
        ->and($node['PGDATABASE'])->toBe('shop')
        ->and(exVariables($result, $project, 'web'))->toBe(['DATABASE_URL' => '${{database.DATABASE_URL}}', 'APP_KEY' => 'k'])
        ->and($project->blueprint->service('web')?->connections[0]->to)->toBe('database')
        ->and($project->blueprint->service('web')?->connections[0]->style)->toBe(ConnectionStyle::Url)
        ->and($project->blueprint->service('jobs')?->connections[0]->to)->toBe('database');

    // The plan itself carries no value: they are kept by ref.
    expect(json_encode($project->blueprint->toArray()))->not->toContain('neon-secret-pw');
});

test('Postmark and Resend keys with a from address become external services', function (): void {
    $source = new ImportInventories;
    $result = exPlan($source, [
        ImportInventories::project('prj-shop', 'Shop', services: [
            $source->app('app-web', 'web', $source->variables([
                'MAIL_MAILER' => 'postmark', 'POSTMARK_TOKEN' => 'pm-0000-1111', 'MAIL_FROM_ADDRESS' => 'shop@example.com',
            ])),
            $source->app('app-news', 'news', $source->variables(['RESEND_API_KEY' => 're_abc123', 'EMAIL_FROM' => 'news@example.com']), repository: 'octo/news'),
            // No from address: nothing to send from, the key stays a variable.
            $source->app('app-api', 'api', $source->variables(['RESEND_API_KEY' => 're_other']), repository: 'octo/api'),
        ]),
    ]);
    $project = $result->plan->projects[0];

    expect($project->blueprint->service('mail')?->external?->preset)->toBe('postmark')
        ->and($project->blueprint->service('mail-2')?->external?->preset)->toBe('resend')
        ->and(exVariables($result, $project, 'mail')['POSTMARK_API_TOKEN'])->toBe('pm-0000-1111')
        ->and(exVariables($result, $project, 'mail')['SMTP_HOST'])->toBe('smtp.postmarkapp.com')
        ->and(exVariables($result, $project, 'web')['POSTMARK_TOKEN'])->toBe('${{mail.POSTMARK_API_TOKEN}}')
        ->and(exVariables($result, $project, 'web')['MAIL_MAILER'])->toBe('postmark')
        ->and($project->blueprint->service('web')?->connections[0]->style)->toBe(ConnectionStyle::Laravel)
        ->and($project->blueprint->service('news')?->connections[0]->style)->toBe(ConnectionStyle::Api)
        ->and(exVariables($result, $project, 'api')['RESEND_API_KEY'])->toBe('re_other')
        ->and($project->blueprint->service('api')?->connections)->toBe([]);
});

test('private addresses of the source stay variables', function (): void {
    $source = new ImportInventories;
    $result = exPlan($source, [
        ImportInventories::project('prj-shop', 'Shop', services: [
            $source->app('app-web', 'web', $source->variables(['REDIS_URL' => 'redis://default:pw@redis.railway.internal:6379'])),
        ]),
    ]);
    $project = $result->plan->projects[0];

    expect(array_filter($project->blueprint->services, static fn (BlueprintService $service): bool => $service->kind === ServiceKind::External))->toBe([]);
});
