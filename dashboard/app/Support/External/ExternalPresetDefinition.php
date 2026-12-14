<?php

declare(strict_types=1);

namespace App\Support\External;

use App\Enums\DatabaseEngine;
use App\Enums\External\ExternalPresetKind;

/**
 * One external service preset (D162), read from
 * resources/external-services/<id>.yaml by ExternalCatalog: what the Add
 * sheet shows, the variables people fill, how they become rows, the
 * read-only check and the signals that find it in variables.
 */
final readonly class ExternalPresetDefinition
{
    public const array CATEGORIES = [
        'email' => 'Email',
        'payments' => 'Payments',
        'ai' => 'AI',
        'monitoring' => 'Monitoring and analytics',
        'auth' => 'Sign-in',
        'database' => 'Databases at a provider',
        'messaging' => 'Messaging and realtime',
        'cms' => 'Content and search',
        'other' => 'Anything else',
    ];

    /**
     * @param  list<ExternalVariableSpec>  $variables
     * @param  list<string>  $keywords
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $category,
        public string $logo,
        public string $serviceName,
        public ExternalPresetKind $kind,
        public bool $provider = true,
        public ?DatabaseEngine $engine = null,
        public array $variables = [],
        public ?ExternalSmtpTemplate $smtp = null,
        public ?ExternalCheckSpec $check = null,
        public ExternalDetectSpec $detect = new ExternalDetectSpec,
        public ?string $docs = null,
        public array $keywords = [],
        public ?string $urlPlaceholder = null,
        public ?string $urlHint = null,
    ) {}

    public function label(): string
    {
        return $this->name;
    }

    /** The logo kind (components/logo); unknown kinds draw a monogram. */
    public function logo(): string
    {
        return $this->logo;
    }

    /** The service name the Add sheet suggests. */
    public function defaultName(): string
    {
        return $this->serviceName;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? 'Anything else';
    }

    /** A short noun for the node's subtitle ("Payments", "AI"). */
    public function categoryNoun(): string
    {
        return match ($this->category) {
            'monitoring' => 'Monitoring',
            'database' => 'Database',
            'messaging' => 'Messaging',
            'cms' => 'Content',
            'other' => 'Keys and values',
            default => self::CATEGORIES[$this->category] ?? 'Keys and values',
        };
    }

    public function sendsEmail(): bool
    {
        return $this->kind === ExternalPresetKind::Email;
    }

    /** The engine whose variable names and connection styles a database preset uses. */
    public function engine(): ?DatabaseEngine
    {
        return $this->kind === ExternalPresetKind::Database ? $this->engine : null;
    }

    /**
     * A provider with a fixed address: the node says "At Postmark". Others
     * say where they are from the values ("At db.example.com").
     */
    public function isProvider(): bool
    {
        return $this->provider && $this->kind !== ExternalPresetKind::Values;
    }

    /** Whether the dashboard can check the values read only (D159, R60). */
    public function isCheckable(): bool
    {
        return $this->check instanceof ExternalCheckSpec;
    }

    public function isValues(): bool
    {
        return $this->kind === ExternalPresetKind::Values;
    }

    /** The connection URL variable of a database preset: the engine's own name. */
    public function urlKey(): string
    {
        return match ($this->engine) {
            DatabaseEngine::MongoDb => 'MONGO_URL',
            DatabaseEngine::Redis, DatabaseEngine::Valkey => 'REDIS_URL',
            default => 'DATABASE_URL',
        };
    }

    public function variable(string $key): ?ExternalVariableSpec
    {
        return array_find($this->variables, static fn (ExternalVariableSpec $variable): bool => $variable->key === $key);
    }
}
