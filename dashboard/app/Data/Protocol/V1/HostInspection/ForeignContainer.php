<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * A container launchroom didn't create (protocol ForeignContainer). Its
 * variable values, `sealedLabels` and a custom command are in the
 * result's sealed values under its `id`.
 */
final class ForeignContainer extends Data
{
    /**
     * @param  list<string>|null  $imageDigests  registry digests; none: built or loaded on the server
     * @param  list<string>|null  $envKeys  the variables in the sealed values
     * @param  array<string, string>|null  $labels  labels in clear
     * @param  list<string>|null  $sealedLabels  labels only in the sealed values
     * @param  list<string>|null  $exposedPorts  "5432/tcp"
     * @param  list<ForeignPort>|null  $ports
     * @param  list<ForeignMount>|null  $mounts
     * @param  list<ForeignNetLink>|null  $networks
     * @param  list<string>|null  $flags  socket_mount, privileged, host_network, host_pid, host_ipc, devices, cap_add
     */
    public function __construct(
        #[Regex('/^[a-f0-9]{64}$/D')]
        public string $id,
        #[Max(512)]
        public string $name,
        #[Max(32)]
        public string $state,
        public string $created,
        #[Max(512)]
        public ?string $image = null,
        #[Regex('/^sha256:[a-f0-9]{64}$/D')]
        public ?string $imageId = null,
        public ?array $imageDigests = null,
        public ?string $startedAt = null,
        public ?string $finishedAt = null,
        public int $exitCode = 0,
        public ?ForeignCompose $compose = null,
        public ?array $envKeys = null,
        public ?array $labels = null,
        public ?array $sealedLabels = null,
        public bool $customCommand = false,
        #[Max(1024)]
        public ?string $workingDir = null,
        #[Max(64)]
        public ?string $user = null,
        public ?array $exposedPorts = null,
        public ?array $ports = null,
        public ?array $mounts = null,
        public ?array $networks = null,
        #[Max(256)]
        public ?string $networkMode = null,
        #[Max(32)]
        public ?string $restartPolicy = null,
        #[Min(0)]
        public int $memoryBytes = 0,
        #[Min(0)]
        public int $nanoCpus = 0,
        public bool $healthcheck = false,
        public ?array $flags = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'created' => ['required', 'date'],
            'startedAt' => ['sometimes', 'nullable', 'date'],
            'finishedAt' => ['sometimes', 'nullable', 'date'],
            'imageDigests' => ['sometimes', 'nullable', 'array', 'list', 'max:8'],
            'imageDigests.*' => ['string', 'max:512'],
            'envKeys' => ['sometimes', 'nullable', 'array', 'list', 'max:256'],
            'envKeys.*' => ['string', 'distinct', 'max:256', 'not_regex:/[=\x00-\x1f\x7f]/'],
            'labels' => ['sometimes', 'nullable', 'array', 'max:128'],
            'labels.*' => ['string', 'max:1024'],
            'sealedLabels' => ['sometimes', 'nullable', 'array', 'list', 'max:128'],
            'sealedLabels.*' => ['string', 'max:256'],
            'exposedPorts' => ['sometimes', 'nullable', 'array', 'list', 'max:64'],
            'exposedPorts.*' => ['string', 'regex:/^[0-9]{1,5}\/(tcp|udp|sctp)$/D'],
            'ports' => ['sometimes', 'nullable', 'array', 'list', 'max:64'],
            'mounts' => ['sometimes', 'nullable', 'array', 'list', 'max:64'],
            'networks' => ['sometimes', 'nullable', 'array', 'list', 'max:16'],
            'flags' => ['sometimes', 'nullable', 'array', 'list', 'max:8'],
            'flags.*' => ['string', 'in:socket_mount,privileged,host_network,host_pid,host_ipc,devices,cap_add'],
        ];
    }
}
