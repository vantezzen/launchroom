<?php

declare(strict_types=1);

namespace App\Data\External;

use App\Enums\External\ExternalPreviewValues;
use Spatie\LaravelData\Data;

/**
 * Settings → Connection of an external service (D159): the preset, this
 * environment's fields (secrets as set or not, never their values), the
 * last check, what connections inject and which values previews get.
 */
final class ExternalSettingsData extends Data
{
    /**
     * @param  list<ExternalFieldValueData>  $fields
     * @param  list<ExternalStyleData>  $styles
     * @param  list<string>  $connectedTo  names of the services connected to it
     */
    public function __construct(
        /** The preset id (D162). */
        public string $preset,
        public string $label,
        public string $logo,
        public bool $checkable,
        /** A provider at a fixed address: the hero says "At Postmark". */
        public bool $provider,
        public array $fields,
        public bool $configured,
        public ?ExternalCheckData $check,
        public array $styles,
        public array $connectedTo,
        public ExternalPreviewValues $previews,
        /** The environment previews copy from now; null: previews get no values. */
        public ?string $previewSource,
        /** "Production secrets must differ from preview" is on: production's values can't reach previews. */
        public bool $productionLocked,
        public bool $canManage,
        public bool $isPreview,
    ) {}
}
