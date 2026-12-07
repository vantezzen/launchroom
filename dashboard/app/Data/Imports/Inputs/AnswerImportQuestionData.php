<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use App\Enums\Imports\NeedsYouChoice;
use SensitiveParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * POST imports/{importRun}/answers: the answer to one Needs-you question
 * (docs/25 §5), in planning or while the run waits. A pasted value
 * (`value`, value_unknown) is sealed into the run's vault and answered by
 * its ref; it never comes back.
 */
final class AnswerImportQuestionData extends Data
{
    public function __construct(
        #[Max(512)]
        public string $questionId,
        public NeedsYouChoice $choice,
        #[Hidden, SensitiveParameter, Max(65536)]
        public ?string $value = null,
        /** A project name (rename), a cron expression (set_schedule), an access key id (provide_keys, sealed with `value`, its secret) or the volume name typed to confirm a copy from the server (copy_from_server). */
        #[Max(255)]
        public ?string $text = null,
        /** `srv_…` (use_server). */
        #[Max(40)]
        public ?string $serverId = null,
        /** `ghr_…` / `gir_…` (pick_repository). */
        #[Max(40)]
        public ?string $repositoryId = null,
    ) {}
}
