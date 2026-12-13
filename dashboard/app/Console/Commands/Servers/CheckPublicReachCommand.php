<?php

declare(strict_types=1);

namespace App\Console\Commands\Servers;

use App\Enums\ServerRole;
use App\Enums\Servers\PublicEntryStatus;
use App\Jobs\Servers\CheckPublicReachJob;
use App\Models\Server;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * The scheduled round of D151's reachability check: online edges that
 * report NAT in front of them, and public entries not moved yet. Servers
 * with their public address on an interface are never probed.
 */
#[Signature('launchroom:servers:check-public-reach')]
#[Description('Check whether the internet reaches edges behind NAT and new public entries on port 80')]
final class CheckPublicReachCommand extends Command
{
    public function handle(): int
    {
        $servers = Server::query()
            ->online()
            ->whereNotNull('public_ipv4')
            ->where(static function (Builder $query): void {
                $query->where(static function (Builder $edge): void {
                    $edge->where('behind_nat', true)->whereJsonContains('roles', ServerRole::Edge->value);
                })->orWhereIn('public_entry', [PublicEntryStatus::Checking->value, PublicEntryStatus::Unreachable->value]);
            })
            ->get(['id']);

        foreach ($servers as $server) {
            dispatch(new CheckPublicReachJob($server->id));
        }

        return self::SUCCESS;
    }
}
