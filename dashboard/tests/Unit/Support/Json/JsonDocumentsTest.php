<?php

declare(strict_types=1);

use App\Support\Json\JsonDocuments;

test('documents are compared by content: key order and spacing do not count, types and list order do', function (string $a, string $b, bool $same): void {
    expect(JsonDocuments::same($a, $b))->toBe($same);
})->with([
    'jsonb order and spacing' => ['{"a":1,"b":{"c":null,"d":[1,2]}}', '{"b": {"d": [1, 2], "c": null}, "a": 1}', true],
    'another value' => ['{"a":1}', '{"a": 2}', false],
    'another type' => ['{"a":"1"}', '{"a": 1}', false],
    'numeric strings that are loosely equal' => ['{"a":"1e3"}', '{"a": "1000"}', false],
    'list order' => ['[1,2]', '[2, 1]', false],
    'a key more' => ['{"a":1,"b":null}', '{"a": 1}', false],
    'null instead of a missing key' => ['{"a":null}', '{"b": null}', false],
    'a value where a list was' => ['{"a":[]}', '{"a": null}', false],
]);
