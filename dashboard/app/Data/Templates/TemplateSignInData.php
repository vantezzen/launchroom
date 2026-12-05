<?php

declare(strict_types=1);

namespace App\Data\Templates;

use Spatie\LaravelData\Data;

/**
 * How to sign in to a template's app the first time (U27): a default user
 * and either the default password the app ships with or the generated
 * variable that holds it. Shown as a callout with copy buttons, never as
 * body text.
 */
final class TemplateSignInData extends Data
{
    public function __construct(
        public string $user,
        /** A published default ("umami"); change it after the first sign-in. */
        public ?string $password = null,
        /** The variable of the main service that holds a generated password. */
        public ?string $passwordVariable = null,
    ) {}
}
