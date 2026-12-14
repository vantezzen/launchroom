<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Enums\External\ExternalPreviewValues;
use App\Enums\ServiceSourceType;
use App\Exceptions\DomainRuleViolation;
use App\Support\External\ExternalCatalog;
use App\Support\External\ExternalPresetDefinition;
use App\Support\Variables\VariableKey;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * An external service (D159): something that runs elsewhere, which apps
 * reach through the variables it holds per environment. The source keeps
 * what is the same everywhere: the preset, a key/values preset's keys and
 * which values previews get. The values themselves are variables of the
 * service (secrets sealed like every secret), never part of the source.
 */
final class ExternalSource extends Data implements ServiceSource
{
    public const int MAX_KEYS = 16;

    /**
     * @param  list<ExternalKey>  $keys  key/values preset only
     */
    public function __construct(
        /** A preset id of ExternalCatalog (resources/external-services, D162). */
        public string $preset,
        #[DataCollectionOf(ExternalKey::class)]
        public array $keys = [],
        public ExternalPreviewValues $previews = ExternalPreviewValues::Staging,
    ) {}

    /** `Postmark (external)`. */
    public function label(): string
    {
        return ExternalCatalog::find($this->preset)?->label() ?? $this->preset;
    }

    /**
     * The preset's definition. An id the catalog doesn't know never gets
     * stored (assertUsable); shipped ids are never removed.
     */
    public function definition(): ExternalPresetDefinition
    {
        return ExternalCatalog::get($this->preset);
    }

    /**
     * @return list<string>
     */
    public function keyNames(): array
    {
        return array_map(static fn (ExternalKey $key): string => $key->key, $this->keys);
    }

    /**
     * A key/values preset names 1 to 16 valid keys, each once; the other
     * presets name none (their keys come from the preset).
     *
     * @throws DomainRuleViolation
     */
    public function assertUsable(): void
    {
        $names = $this->keyNames();
        $preset = ExternalCatalog::find($this->preset) ?? throw DomainRuleViolation::on('preset', 'Pick one of the external services launchroom knows.');

        if (! $preset->isValues()) {
            if ($names !== []) {
                throw DomainRuleViolation::on('keys', "{$preset->label()} has its own keys.");
            }

            return;
        }

        if ($names === [] || count($names) > self::MAX_KEYS) {
            throw DomainRuleViolation::on('keys', 'Add one to '.self::MAX_KEYS.' keys.');
        }

        foreach ($names as $name) {
            if (! VariableKey::isValid($name)) {
                throw DomainRuleViolation::on('keys', "“{$name}” isn’t a valid variable name.");
            }
        }

        if (count(array_unique($names)) !== count($names)) {
            throw DomainRuleViolation::on('keys', 'Each key needs its own name.');
        }
    }

    public function type(): ServiceSourceType
    {
        return ServiceSourceType::External;
    }
}
