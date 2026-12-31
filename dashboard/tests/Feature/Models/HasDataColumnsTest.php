<?php

declare(strict_types=1);

use App\Data\Protocol\V1\ImageFacts;
use App\Models\Concerns\HasDataColumns;
use App\Models\Deployment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Symfony\Component\Finder\Finder;
use Tests\Support\DeploymentUi;

test('every model with a Data column uses HasDataColumns', function (): void {
    $missing = [];
    $models = 0;

    foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php') as $file) {
        $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

        if (! is_subclass_of($class, Model::class) || new ReflectionClass($class)->isAbstract()) {
            continue;
        }

        $models++;
        $data = array_filter((new $class)->getCasts(), static function (mixed $cast): bool {
            $type = is_string($cast) ? Str::before($cast, ':') : '';

            return is_subclass_of($type, BaseData::class) || is_subclass_of($type, BaseDataCollectable::class);
        });

        if ($data !== [] && ! in_array(HasDataColumns::class, class_uses_recursive($class), true)) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([])
        ->and($models)->toBeGreaterThan(50);
});

test('a column that is read twice is the same object, and a change to it is saved', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $deployment->forceFill(['image_facts' => new ImageFacts('app', [8080])])->save();
    $deployment = Deployment::query()->findOrFail($deployment->id);
    $facts = $deployment->image_facts;

    expect($deployment->image_facts)->toBe($facts)
        ->and($deployment->isDirty())->toBeFalse();

    $facts->user = 'node';
    expect($deployment->isDirty('image_facts'))->toBeTrue();
    $deployment->save();

    expect($deployment->image_facts)->toBe($facts)
        ->and($deployment->fresh()->image_facts?->user)->toBe('node');
});

test('a column emptied during a save stays empty', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $deployment->forceFill(['image_facts' => new ImageFacts('app')])->save();
    $deployment = Deployment::query()->findOrFail($deployment->id);
    expect($deployment->image_facts)->not->toBeNull();

    Deployment::saving(static function (Deployment $saved): void {
        $saved->forceFill(['image_facts' => null]);
    });
    $deployment->forceFill(['short_gap' => ! $deployment->short_gap])->save();

    expect($deployment->image_facts)->toBeNull()
        ->and($deployment->fresh()->image_facts)->toBeNull();
});
