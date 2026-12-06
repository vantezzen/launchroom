<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * One variable of an `app.json` `env` section. `value` is the default the
 * repository writes (never a production secret, but sealed by readers like
 * every value); `generator: secret` asks Heroku to generate one.
 */
final readonly class AppJsonVariable
{
    public function __construct(
        public string $key,
        public ?string $description = null,
        public ?string $value = null,
        public bool $required = true,
        public ?string $generator = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['key' => $this->key, 'description' => $this->description, 'value' => $this->value === null ? null : '[redacted]', 'required' => $this->required, 'generator' => $this->generator];
    }
}
