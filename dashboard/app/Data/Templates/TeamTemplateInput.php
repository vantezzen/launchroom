<?php

declare(strict_types=1);

namespace App\Data\Templates;

use App\Enums\Templates\TeamTemplateSource;
use App\Models\Templates\TeamTemplate;
use Spatie\LaravelData\Data;

/**
 * A template the team adds (D136): the file's content (uploaded or pasted)
 * or the https address launchroom reads it from.
 */
final class TeamTemplateInput extends Data
{
    public function __construct(
        public TeamTemplateSource $source,
        public ?string $content = null,
        public ?string $url = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'content' => ['nullable', 'string', 'max:'.TeamTemplate::MAX_BYTES, 'required_unless:source,url'],
            'url' => ['nullable', 'string', 'max:2048', 'required_if:source,url'],
        ];
    }
}
