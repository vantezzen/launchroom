<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * One `envVars` entry of a `render.yaml`: a value, a generated value, a
 * value asked for in Render's dashboard (`sync: false`), a property of a
 * database (`fromDatabase`) or service (`fromService`), or a whole
 * environment group (`fromGroup`, then `key` is null).
 */
final readonly class RenderYamlVariable
{
    public function __construct(
        public ?string $key,
        public ?string $value = null,
        public ?string $previewValue = null,
        public bool $generated = false,
        public bool $prompted = false,
        public ?string $fromDatabase = null,
        public ?string $fromService = null,
        public ?string $fromServiceType = null,
        /** `connectionString`, `host`, `port`, `hostport`, `user`, `password`, `database`, ... */
        public ?string $property = null,
        public ?string $envVarKey = null,
        public ?string $group = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['key' => $this->key, 'value' => $this->value === null ? null : '[redacted]', 'previewValue' => $this->previewValue === null ? null : '[redacted]', 'fromDatabase' => $this->fromDatabase, 'fromService' => $this->fromService, 'property' => $this->property, 'envVarKey' => $this->envVarKey, 'group' => $this->group];
    }
}
