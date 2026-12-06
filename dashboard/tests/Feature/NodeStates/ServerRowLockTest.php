<?php

declare(strict_types=1);

use App\Actions\Servers\RenderNodeState;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Projects;

/*
 * Parallel deployments on one server (a template's six services, imports of
 * three projects at once) deadlocked while rendering the server's NodeState:
 * each had inserted a placement referencing the server, which makes Postgres
 * take a FOR KEY SHARE lock on the server row, and then asked for FOR UPDATE
 * on that row to bump the version. FOR UPDATE conflicts with the other
 * transaction's key-share lock, so each waited for the other. The render and
 * the report lock the row FOR NO KEY UPDATE (Server::ROW_LOCK), which still
 * serializes them but leaves key-share locks alone.
 *
 * The other deployment runs in a second database session, so the fixture is
 * committed for this test and removed again afterwards.
 */

beforeEach(fn () => Projects::useTestKek());

/**
 * Runs $while with a second session holding the lock a transaction takes on
 * the server row when it inserts a row that references it (a placement, a
 * volume's server, a NodeState version). $while runs in a transaction that
 * gives up after 3 s instead of waiting for that session.
 *
 * @param  Closure(Server): void  $while
 */
function withKeyShareOnServer(Closure $while): void
{
    $team = Team::factory()->create();
    [$server] = Projects::server($team);
    DB::commit();

    config(['database.connections.lockprobe' => config('database.connections.pgsql')]);
    /** @var ConnectionInterface $probe */
    $probe = DB::connection('lockprobe');

    try {
        $probe->beginTransaction();
        $probe->select('SELECT id FROM servers WHERE id = ? FOR KEY SHARE', [$server->id]);

        DB::beginTransaction();
        DB::statement("SET LOCAL lock_timeout = '3s'");

        try {
            $while($server);
        } finally {
            DB::rollBack();
        }
    } finally {
        $probe->rollBack();
        DB::purge('lockprobe');
        DB::table('teams')->where('id', $team->id)->delete();
        // RefreshDatabase rolls its transaction back after the test.
        DB::beginTransaction();
    }
}

it('renders a server while another deployment holds a key-share lock on it', function (): void {
    withKeyShareOnServer(function (Server $server): void {
        $render = resolve(RenderNodeState::class)->handle($server);

        expect($render->failed())->toBeFalse()
            ->and($render->version->version)->toBe(1);
    });
});

it('records a report while another deployment holds a key-share lock on the server', function (): void {
    withKeyShareOnServer(function (Server $server): void {
        Projects::report($server);

        expect($server->refresh()->last_report_at)->not->toBeNull();
    });
});
