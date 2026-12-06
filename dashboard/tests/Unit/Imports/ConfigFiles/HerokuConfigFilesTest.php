<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\AppJson;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\HerokuYml;
use App\Support\Imports\ConfigFiles\Procfile;

/*
| docs/25 §2.2: the Heroku repository files the reader adds to an app
| (Procfile, app.json, heroku.yml), parsed purely with hard limits.
*/

test('a Procfile lists its process types and skips comments and lines that aren’t processes', function (): void {
    $procfile = Procfile::parse("# processes\nweb: bundle exec puma -C config/puma.rb\r\nworker:bundle exec sidekiq\n\nrelease: bin/rails db:migrate\nnot a process\nweb.2: nope\n");

    expect($procfile->processes)->toBe([
        'web' => 'bundle exec puma -C config/puma.rb',
        'worker' => 'bundle exec sidekiq',
        'release' => 'bin/rails db:migrate',
    ])
        ->and($procfile->web())->toBe('bundle exec puma -C config/puma.rb')
        ->and($procfile->release())->toBe('bin/rails db:migrate')
        ->and($procfile->command('clock'))->toBeNull()
        ->and($procfile->ignored)->toBe([6, 7]);
});

test('a repeated process type keeps its last line', function (): void {
    expect(Procfile::parse("web: one\nweb: two\n")->processes)->toBe(['web' => 'two']);
});

test('a Procfile has limits', function (): void {
    expect(fn (): Procfile => Procfile::parse(str_repeat('a', Procfile::MAX_BYTES + 1)))->toThrow(ConfigFileInvalid::class, 'Procfile is larger than 64 KB');
    expect(fn (): Procfile => Procfile::parse("web: \xff\xfe"))->toThrow(ConfigFileInvalid::class);

    $many = implode("\n", array_map(static fn (int $n): string => "p{$n}: run {$n}", range(1, Procfile::MAX_PROCESSES + 5)));
    $parsed = Procfile::parse($many);
    expect($parsed->processes)->toHaveCount(Procfile::MAX_PROCESSES)
        ->and($parsed->ignored)->toHaveCount(5);

    expect(Procfile::parse('web: '.str_repeat('x', Procfile::MAX_COMMAND + 1))->processes)->toBe([]);
});

test('app.json gives variables with descriptions, review app values, scripts, formation and add-ons', function (): void {
    $json = AppJson::parse((string) json_encode([
        'name' => 'acme-web',
        'stack' => 'heroku-24',
        'env' => [
            'RAILS_ENV' => 'production',
            'SECRET_KEY_BASE' => ['description' => 'Signs cookies', 'generator' => 'secret'],
            'STRIPE_KEY' => ['description' => 'Stripe API key', 'required' => true],
            'FEATURE_X' => ['value' => true, 'required' => false],
            '1BAD' => 'x',
        ],
        'environments' => ['review' => [
            'env' => ['RAILS_ENV' => 'review'],
            'scripts' => ['postdeploy' => 'bin/rails db:seed'],
            'addons' => ['heroku-postgresql:essential-0'],
        ]],
        'scripts' => ['postdeploy' => 'bin/rails db:schema:load', 'pr-predestroy' => ['command' => 'bin/cleanup']],
        'formation' => ['web' => ['quantity' => 1, 'size' => 'basic'], 'worker' => ['quantity' => 0]],
        'addons' => ['heroku-postgresql', ['plan' => 'heroku-redis:mini', 'as' => 'REDIS']],
        'buildpacks' => [['url' => 'heroku/ruby'], ['url' => 'heroku/nodejs']],
    ]));

    expect($json->name)->toBe('acme-web')
        ->and(array_keys($json->env))->toBe(['RAILS_ENV', 'SECRET_KEY_BASE', 'STRIPE_KEY', 'FEATURE_X'])
        ->and($json->env['RAILS_ENV']->value)->toBe('production')
        ->and($json->env['SECRET_KEY_BASE']->generator)->toBe('secret')
        ->and($json->env['STRIPE_KEY']->description)->toBe('Stripe API key')
        ->and($json->env['STRIPE_KEY']->value)->toBeNull()
        ->and($json->env['FEATURE_X']->value)->toBe('true')
        ->and($json->env['FEATURE_X']->required)->toBeFalse()
        ->and($json->ignored)->toBe(['1BAD'])
        ->and($json->reviewVariables()['RAILS_ENV']->value)->toBe('review')
        ->and($json->scripts)->toBe(['postdeploy' => 'bin/rails db:schema:load', 'pr-predestroy' => 'bin/cleanup'])
        ->and($json->reviewScripts)->toBe(['postdeploy' => 'bin/rails db:seed'])
        ->and($json->formation)->toBe(['web' => 1, 'worker' => 0])
        ->and($json->addons)->toBe(['heroku-postgresql', 'heroku-redis:mini'])
        ->and($json->reviewAddons)->toBe(['heroku-postgresql:essential-0'])
        ->and($json->buildpacks)->toBe(['heroku/ruby', 'heroku/nodejs']);
});

test('app.json values never show up when it is dumped', function (): void {
    $json = AppJson::parse('{"env": {"API_KEY": "app-json-secret-value"}}');

    expect(print_r($json, true))->not->toContain('app-json-secret-value');
});

test('app.json refuses what isn’t an object, invalid JSON and too much', function (string $text, string $message): void {
    expect(fn (): AppJson => AppJson::parse($text))->toThrow(ConfigFileInvalid::class, $message);
})->with([
    'a list' => ['[1, 2]', 'app.json isn’t valid'],
    'not JSON' => ['{"env": ', 'app.json isn’t valid'],
    'too deep' => [str_repeat('{"a":', 40).'1'.str_repeat('}', 40), 'app.json isn’t valid'],
    'too large' => ['{"name": "'.str_repeat('a', AppJson::MAX_BYTES).'"}', 'larger than 64 KB'],
]);

test('heroku.yml gives Docker builds, build arguments, the release command and run commands', function (): void {
    $yml = HerokuYml::parse(<<<'YAML'
        setup:
          addons:
            - plan: heroku-postgresql
              as: DATABASE
        build:
          docker:
            web: Dockerfile
            worker:
              dockerfile: worker/Dockerfile
          config:
            RAILS_ENV: production
            BAD-KEY: x
        release:
          command:
            - ./bin/release.sh
            - "--with spaces"
          image: web
        run:
          web: bundle exec puma -C config/puma.rb
          worker:
            command:
              - bundle
              - exec
              - sidekiq
            image: worker
          asset-syncer:
            command: [python, sync.py]
            image: web
        YAML);

    expect($yml->dockerfiles)->toBe(['web' => 'Dockerfile', 'worker' => 'worker/Dockerfile'])
        ->and($yml->dockerfile('asset-syncer'))->toBe('Dockerfile')
        ->and($yml->buildArgs)->toBe(['RAILS_ENV' => 'production'])
        ->and($yml->release)->toBe("./bin/release.sh '--with spaces'")
        ->and($yml->releaseImage)->toBe('web')
        ->and($yml->run)->toBe(['web' => 'bundle exec puma -C config/puma.rb', 'worker' => 'bundle exec sidekiq', 'asset-syncer' => 'python sync.py'])
        ->and($yml->addons)->toBe(['heroku-postgresql']);
});

test('heroku.yml refuses invalid YAML, PHP tags, alias bombs and too much', function (string $text): void {
    expect(fn (): HerokuYml => HerokuYml::parse($text))->toThrow(ConfigFileInvalid::class);
})->with([
    'invalid' => ["build:\n  docker: [\n"],
    'a list' => ["- a\n- b\n"],
    'a PHP object' => ["build: !php/object 'O:8:\"stdClass\":0:{}'\n"],
    'aliases' => [implode("\n", array_map(static fn (int $n): string => "a{$n}: &a{$n} [*a0, *a0]", range(0, 70)))],
    'too large' => ['run: {web: "'.str_repeat('a', HerokuYml::MAX_BYTES).'"}'],
]);

test('an empty heroku.yml is nothing', function (): void {
    expect(HerokuYml::parse("# nothing\n"))->toEqual(new HerokuYml);
});
