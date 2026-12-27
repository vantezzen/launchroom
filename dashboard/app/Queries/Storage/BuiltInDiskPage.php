<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Storage\BuiltInDiskPageData;
use App\Enums\DaemonTaskStatus;
use App\Models\Server;
use App\Models\User;
use App\Queries\ServerDisk;
use App\Queries\ServerTests;
use App\Support\Links;
use App\Support\Servers\ServerLocations;
use Illuminate\Support\Facades\Gate;

/** Props of the page of a server's built-in disk (D170, docs/08 "Storage"). Callers authorize. */
final readonly class BuiltInDiskPage
{
    public function __construct(
        private StoragePages $pages,
        private StorageMoves $moves,
        private ServerDisk $disk,
        private ServerTests $tests,
    ) {}

    public function for(Server $server, User $user): BuiltInDiskPageData
    {
        $canUpdate = Gate::forUser($user)->allows('update', $server);
        $disk = $this->disk->builtIn($server, $canUpdate);
        $test = $this->tests->for($server, $canUpdate);
        $status = $test?->task?->status;

        return new BuiltInDiskPageData(
            teamId: $server->team->public_id,
            host: $this->pages->builtIn($server, $disk->forecast),
            place: ServerLocations::for($server)?->label,
            disk: $disk,
            moves: $this->moves->open($server->team_id, $user, $server),
            can: $this->pages->can($server->team_id, $user),
            retired: $this->pages->retired($server),
            retiredHref: Links::server($server, 'settings', [], 'storage'),
            canTest: $test?->canRun === true,
            testing: $status instanceof DaemonTaskStatus && ! $status->isTerminal(),
            testFailed: $status === DaemonTaskStatus::Failed,
        );
    }
}
