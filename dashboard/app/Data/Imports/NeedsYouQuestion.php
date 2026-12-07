<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\NeedsYouWait;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;

/**
 * One decision the import can't make (docs/25 §6.2). `id` is stable across
 * plans (`type:subject[:detail]`), so answers survive every recomputation.
 * The fields after `subject` are the facts its one component shows; the
 * type says which are set. Never a value.
 */
final class NeedsYouQuestion extends Data
{
    /**
     * @param  list<NeedsYouChoice>  $choices
     * @param  list<ImportServerData>  $servers  choose_server: the team's servers with their room
     */
    public function __construct(
        public string $id,
        public NeedsYouType $type,
        public NeedsYouWait $wait,
        /** The source item it is about. */
        public string $subject,
        public string $title,
        #[WithCast(NeedsYouChoicesCast::class)]
        public array $choices,
        public ?string $project = null,
        public ?string $detail = null,
        public ?NeedsYouAnswer $answer = null,
        /** value_unknown: the variable; null service key: a shared variable. */
        public ?string $variable = null,
        public ?string $service = null,
        /** domain_taken, name_taken: the hostname or the suggested name. */
        public ?string $suggestion = null,
        public array $servers = [],
        public ?DataUnlock $unlock = null,
        /** registry_credentials: the registry host. */
        public ?string $registry = null,
        /** volume_data: where it is mounted. */
        public ?string $mountPath = null,
        /** volume_data: the old platform's volume on the same server, which the user types to copy it (D142). */
        public ?string $volume = null,
        /** unsupported_extension: the extension. */
        public ?string $extension = null,
        /** cron_schedule: the command it runs. pick_repository: the repository at the source. */
        public ?string $command = null,
        public ?string $repository = null,
        /**
         * The choice the plan follows until one is given, when it depends on
         * this question's subject (persistent_redis: Copy when the source is
         * reachable); null: the type's default, if any.
         */
        public ?NeedsYouChoice $default = null,
    ) {}

    /** Answered, or the plan's default applies. */
    public function isSettled(): bool
    {
        return $this->answer instanceof NeedsYouAnswer || $this->defaultChoice() instanceof NeedsYouChoice;
    }

    /** The answer the plan follows: the given one, else the default. */
    public function choice(): ?NeedsYouChoice
    {
        return $this->answer->choice ?? $this->defaultChoice();
    }

    /** The choice the plan assumes without an answer. */
    public function defaultChoice(): ?NeedsYouChoice
    {
        return $this->default ?? $this->type->defaultChoice();
    }
}
