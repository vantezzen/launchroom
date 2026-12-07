<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\V1\HostInspection\ForeignContainer;
use App\Data\Protocol\V1\HostInspection\ForeignNetwork;
use App\Data\Protocol\V1\HostInspection\ForeignVolume;
use App\Data\Protocol\V1\HostInspection\HostDocker;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion.hostInspection (protocol HostInspectionResult, D143,
 * docs/03 §13.6): another platform's containers, volumes and networks on
 * a server. Names, images, ports, mounts and plain labels are in clear;
 * variable values, secret-looking labels and custom commands are only in
 * `sealed` (crypto_box_seal to the task's `sealTo`, JSON
 * `{containerId: {env, labels, cmd, entrypoint}}`), which only the import
 * run's vault opens.
 */
final class HostInspectionResult extends Data
{
    /**
     * @param  list<ForeignContainer>  $containers
     * @param  list<ForeignVolume>  $volumes
     * @param  list<ForeignNetwork>  $networks
     */
    public function __construct(
        public HostDocker $docker,
        public array $containers,
        public array $volumes,
        public array $networks,
        #[Max(1048576), Regex('/^[A-Za-z0-9+\/]+={0,2}$/D')]
        public string $sealed,
        public string $inspectedAt,
        public bool $truncated = false,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'containers' => ['present', 'array', 'list', 'max:500'],
            'volumes' => ['present', 'array', 'list', 'max:1000'],
            'networks' => ['present', 'array', 'list', 'max:200'],
            'inspectedAt' => ['required', 'date'],
        ];
    }
}
