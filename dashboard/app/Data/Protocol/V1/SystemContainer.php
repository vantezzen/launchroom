<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Data;

final class SystemContainer extends Data
{
    public function __construct(
        public bool $enabled,
        public ?string $image = null,
        /** Caddy only: `standby` while another proxy holds 80/443 (D141, feature ingressStandby); null: omitted. */
        public ?string $ingress = null,
    ) {}

    /**
     * @return array<string, bool|string>
     */
    public function toProtocol(): array
    {
        $out = $this->image === null ? ['enabled' => $this->enabled] : ['enabled' => $this->enabled, 'image' => $this->image];

        if ($this->ingress !== null) {
            $out['ingress'] = $this->ingress;
        }

        return $out;
    }
}
