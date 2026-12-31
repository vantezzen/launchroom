<?php

declare(strict_types=1);

use App\Support\Validation\QuickValidator;
use Illuminate\Support\Facades\Validator;

test('every validator of the application is the quick one and follows rules added later', function (): void {
    $validator = Validator::make(['name' => '', 'items' => ['a', 3]], ['name' => ['nullable', 'string'], 'items.*' => ['string']]);

    expect($validator)->toBeInstanceOf(QuickValidator::class)
        ->and($validator->errors()->keys())->toBe(['items.1'])
        ->and($validator->hasRule('name', 'Nullable'))->toBeTrue()
        ->and($validator->hasRule('name', 'Required'))->toBeFalse();

    $validator->setRules(['name' => ['required']]);

    expect($validator->hasRule('name', ['Required', 'Bail']))->toBeTrue()
        ->and($validator->hasRule('name', 'Nullable'))->toBeFalse()
        ->and($validator->hasRule('items.0', 'String'))->toBeFalse()
        ->and($validator->passes())->toBeFalse();
});
