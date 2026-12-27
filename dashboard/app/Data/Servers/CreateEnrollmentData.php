<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\ServerRole;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class CreateEnrollmentData extends Data
{
    /** "Machine type" tiles of the add-server wizard: shapes copy, the waiting picture and the command (a Mac's has no sudo). `entry` is "Public server in front" (D151): serves traffic only, for servers behind NAT. */
    public const array MACHINES = ['cloud', 'dedicated', 'home', 'mac', 'board', 'entry'];

    public const string PUBLIC_ENTRY = 'entry';

    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public array $roles,
        // Display only; host-side names are generated from ids (docs/09 R3).
        #[Max(64), Regex('/^[\pL\pN ._-]+$/u')]
        public ?string $name = null,
        #[In(self::MACHINES)]
        public ?string $machine = null,
        // Seen that some network storage stops answering once servers share a private network (D170).
        public bool $losesStorageAck = false,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'roles' => ['required', 'array', 'min:1', 'max:4'],
            'roles.*' => ['string', 'distinct', Rule::enum(ServerRole::class)],
        ];
    }

    public function isPublicEntry(): bool
    {
        return $this->machine === self::PUBLIC_ENTRY;
    }

    /**
     * @return list<ServerRole>
     */
    public function serverRoles(): array
    {
        return array_values(array_unique(array_map(ServerRole::from(...), $this->roles), SORT_REGULAR));
    }
}
