<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use App\Data\Attributes\PublicIdOf;
use App\Enums\FailureFixAction;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * "Fix and redeploy" on an explained failure (flows §6): the setting the
 * explanation suggests. `add_variable` never comes here: it opens the
 * variable sheet. `free_disk` names the server to free space on,
 * `set_root_directory` the folder to build from.
 */
final class FailureFixData extends Data
{
    public function __construct(
        public FailureFixAction $action,
        #[Min(1), Max(65535)]
        public ?int $port = null,
        #[Min(1), Max(3600)]
        public ?int $seconds = null,
        /** The server to free space on (`free_disk`). */
        #[PublicIdOf('srv')]
        public ?string $server = null,
        /** The folder to build from (`set_root_directory`): one the failed build named. */
        #[Max(1024)]
        public ?string $directory = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'port' => ['nullable', 'required_if:action,set_port', 'integer'],
            'seconds' => ['nullable', 'required_if:action,raise_health_timeout', 'integer'],
            'server' => ['nullable', 'required_if:action,free_disk', 'string'],
            'directory' => ['nullable', 'required_if:action,set_root_directory', 'string', 'regex:'.Grammar::REL_PATH],
        ];
    }
}
