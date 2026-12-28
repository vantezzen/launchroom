<?php

declare(strict_types=1);

namespace App\Data\Mail;

use App\Data\External\ExternalFieldData;
use App\Enums\Mail\MailProvider;
use App\Support\External\ExternalPresetVariables;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One way to send mail as Settings → Email offers it: the preset's name,
 * logo and fields.
 */
final class MailProviderData extends Data
{
    /**
     * @param  list<ExternalFieldData>  $fields
     */
    public function __construct(
        public MailProvider $id,
        public string $name,
        public string $logo,
        /** Sent over HTTPS, so blocked mail ports don't matter. */
        public bool $usesApi,
        #[DataCollectionOf(ExternalFieldData::class)]
        public array $fields,
    ) {}

    /**
     * @return list<self>
     */
    public static function offered(): array
    {
        return array_map(static fn (MailProvider $provider): self => new self(
            $provider,
            $provider->label(),
            $provider->preset()->logo(),
            $provider->usesApi(),
            array_values(array_filter(
                ExternalPresetVariables::fields($provider->source()),
                static fn (ExternalFieldData $field): bool => $field->key !== ExternalPresetVariables::FROM,
            )),
        ), MailProvider::cases());
    }
}
