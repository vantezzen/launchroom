<?php

declare(strict_types=1);

use App\Services\Scheduling\ScheduleLocks;
use App\Services\Scheduling\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Repositories\RedisMasterSupervisorRepository;
use Symfony\Component\Process\Process;

/*
 * deploy/images/dashboard/alive.php answers the horizon and scheduler
 * healthchecks without Laravel. It reads keys other code writes, so it runs
 * here against a real Valkey that Horizon and the heartbeat wrote to.
 */

beforeEach(function (): void {
    $run = 'alive-test-'.Str::lower(Str::random(12)).':';
    config([
        'cache.default' => 'redis',
        'cache.prefix' => 'cache-',
        'database.redis.options.prefix' => $run,
        'horizon.prefix' => $run.'horizon:',
        'database.redis.horizon' => [...config()->array('database.redis.default'), 'options' => ['prefix' => $run.'horizon:']],
    ]);
    app()->forgetInstance('redis');
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    Redis::clearResolvedInstances();
    Cache::clearResolvedInstances();

    $this->config = tempnam(sys_get_temp_dir(), 'alive');
    file_put_contents($this->config, '<?php return '.var_export(['cache' => config('cache'), 'database' => config('database'), 'horizon' => config('horizon')], true).';');
    $this->masters = new RedisMasterSupervisorRepository(resolve('redis'));
    $this->alive = function (string $what): array {
        $process = new Process([PHP_BINARY, '-n', '-d', 'extension=redis', '/var/www/install/alive.php', $what, $this->config]);

        return [$process->run(), trim($process->getOutput())];
    };
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    resolve('redis')->connection('horizon')->del('masters', 'master:one');
    Cache::store('redis')->forget('launchroom:scheduler:heartbeat');
    unlink($this->config);
});

test('Horizon counts as alive while a master writes its state, not once it hangs or is paused', function (): void {
    expect(($this->alive)('horizon'))->toBe([1, 'Horizon is inactive.']);

    $master = new MasterSupervisor('testing');
    $master->name = 'one';
    $this->masters->update($master);
    expect(($this->alive)('horizon'))->toBe([0, '']);

    $master->working = false;
    $this->masters->update($master);
    expect(($this->alive)('horizon'))->toBe([1, 'Horizon is paused.']);

    // Hung: the last state is 15 seconds old.
    $master->working = true;
    CarbonImmutable::setTestNow(CarbonImmutable::now()->subSeconds(15));
    $this->masters->update($master);
    expect(($this->alive)('horizon'))->toBe([1, 'Horizon is inactive.']);
});

test('the scheduler counts as alive while its heartbeat is under 3 minutes old', function (): void {
    expect(($this->alive)('scheduler'))->toBe([1, 'The scheduler has not written a heartbeat yet.']);

    $heartbeat = new SchedulerHeartbeat(Cache::store('redis'), resolve(ScheduleLocks::class));
    $heartbeat->beat(new Schedule);
    expect(($this->alive)('scheduler'))->toBe([0, '']);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinutes(4));
    $heartbeat->beat(new Schedule);
    [$exit, $output] = ($this->alive)('scheduler');
    expect($exit)->toBe(1)->and($output)->toMatch('/^The scheduler\'s last heartbeat was 24[0-9] seconds ago\.$/');
});

test('without a cached configuration the container is still starting', function (): void {
    $process = new Process([PHP_BINARY, '-n', '-d', 'extension=redis', '/var/www/install/alive.php', 'horizon', '/nonexistent.php']);

    expect($process->run())->toBe(1)->and($process->getOutput())->toContain('still starting');
});
