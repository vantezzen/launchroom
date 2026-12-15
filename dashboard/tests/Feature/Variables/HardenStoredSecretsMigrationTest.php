<?php

declare(strict_types=1);

use App\Enums\VariableType;
use App\Models\Variable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

beforeEach(fn () => Projects::useTestKek());

test('derived credentials saved as config before the rule become secrets; the anon key and browser keys stay', function (): void {
    $world = DeploymentUi::make();
    $world->variable('JWT_SECRET', str_repeat('j', 48), VariableType::Secret);
    $rows = [
        'SERVICE_KEY' => 'jwt("service_role",JWT_SECRET)',
        'MEILI_ADMIN' => 'meilisearch_key("admin",JWT_SECRET)',
        'ANON_KEY' => 'jwt("anon",JWT_SECRET)',
        'NEXT_PUBLIC_KEY' => 'jwt("service_role",JWT_SECRET)',
        'TOKEN_SEED' => 'secret(32)',
    ];

    foreach ($rows as $key => $generator) {
        $variable = $world->variable($key, 'value');
        DB::table('variables')->where('id', $variable->id)->update(['generator' => $generator, 'type' => 'config']);
    }

    /** @var Migration $migration */
    $migration = require database_path('migrations/2027_06_10_300000_harden_stored_secrets.php');
    $migration->up();

    $types = Variable::query()->where('project_id', $world->project->id)->whereIn('key', array_keys($rows))->pluck('type', 'key')->map(fn (VariableType $type): string => $type->value)->all();

    expect($types)->toMatchArray([
        'SERVICE_KEY' => 'secret',
        'MEILI_ADMIN' => 'secret',
        'ANON_KEY' => 'config',
        'NEXT_PUBLIC_KEY' => 'config',
        'TOKEN_SEED' => 'config',
    ]);
});
