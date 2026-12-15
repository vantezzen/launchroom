<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;

/**
 * Listeners are wired one way: event discovery reads the parameter type of
 * handle() (or of each handle*() method, as Laravel's discovery does). A listener without that parameter would never run, and one
 * also registered by hand would run twice.
 *
 * @return list<class-string>
 */
function listenerClasses(): array
{
    $classes = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app/Listeners')->name('*.php') as $file) {
        $classes[] = 'App\\Listeners\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
    }

    sort($classes);

    return $classes;
}

/**
 * @param  class-string  $listener
 * @return list<class-string>
 */
function listenedEvents(string $listener): array
{
    $events = [];

    foreach (new ReflectionClass($listener)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (! str_starts_with($method->getName(), 'handle')) {
            continue;
        }

        $type = ($method->getParameters()[0] ?? null)?->getType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($types as $named) {
            if ($named instanceof ReflectionNamedType && ! $named->isBuiltin()) {
                $events[] = $named->getName();
            }
        }
    }

    return $events;
}

test('every listener takes the event it handles', function (string $listener): void {
    expect(listenedEvents($listener))->not->toBeEmpty();
})->with(listenerClasses());

test('every listener is registered exactly once for each event it handles', function (string $listener): void {
    $raw = Event::getRawListeners();

    foreach (listenedEvents($listener) as $event) {
        $registrations = array_filter($raw[$event] ?? [], static fn (mixed $entry): bool => is_string($entry) && Str::before($entry, '@') === $listener);

        expect($registrations)->toHaveCount(1, "{$listener} for {$event}");
    }
})->with(listenerClasses());
