<?php

declare(strict_types=1);

use App\Models\InstanceSettings;
use App\Models\User;
use App\Queries\ControlPlaneHealth;
use App\Services\Backups\ControlPlaneKeyBundle;
use App\Services\Backups\Process\ResticCli;
use App\Services\Backups\RecoveryKey;
use Tests\Support\Backups;
use Tests\Support\Projects;

/*
 * `launchroom:restore` and unauthenticated (format-1) key bundles (review
 * L5, docs/14 §9.6): anyone with the recovery kit can seal one, so they are
 * restored only when accepted explicitly, and never next to authenticated ones.
 */

function restorePassphrase(): string
{
    return 'correct horse battery staple';
}

/**
 * The repositories this file created (cleanup never globs the shared temp dir).
 *
 * @return list<string>
 */
function restoreDirs(?string $add = null): array
{
    static $dirs = [];

    if ($add !== null) {
        $dirs[] = $add;

        return $dirs;
    }

    [$taken, $dirs] = [$dirs, []];

    return $taken;
}

/**
 * A stand-in restic serving control-plane runs: `snapshots` prints them,
 * `dump <id>` the file stored under that id.
 *
 * @param  array<string, string>  $bundles  run id => key bundle file
 */
function restoreRepository(array $bundles): string
{
    $dir = sys_get_temp_dir().'/lr-restore-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    restoreDirs($dir);
    $snapshots = [];
    $i = 0;

    foreach ($bundles as $run => $bundle) {
        $i++;
        $keys = str_repeat(dechex($i), 8).str_repeat('a', 56);
        $database = str_repeat(dechex($i), 8).str_repeat('b', 56);
        file_put_contents($dir.'/'.$keys, $bundle);
        $time = sprintf('2026-12-%02dT10:00:00Z', $i);
        $snapshots[] = ['id' => $keys, 'time' => $time, 'tags' => ['kind:control-plane', 'run:'.$run, 'part:keys'], 'paths' => ['/control-plane.keys.json']];
        $snapshots[] = ['id' => $database, 'time' => $time, 'tags' => ['kind:control-plane', 'run:'.$run, 'part:database'], 'paths' => ['/control-plane.pgdump']];
    }

    file_put_contents($dir.'/snapshots.json', json_encode($snapshots));
    file_put_contents($dir.'/restic', <<<SH
        #!/bin/sh
        case "\$1" in
            snapshots) cat {$dir}/snapshots.json ;;
            dump) cat "{$dir}/\$2" ;;
            *) exit 1 ;;
        esac
        SH);
    chmod($dir.'/restic', 0700);
    app()->instance(ResticCli::class, new ResticCli($dir.'/restic', $dir.'/cache', 60));

    return $dir;
}

/**
 * A format-1 and a format-2 bundle for run $run.
 *
 * @return array{string, string}
 */
function restoreBundles(string $run, string $databaseSnapshot): array
{
    $kdf = RecoveryKey::newKdf(SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE);
    $public = RecoveryKey::publicKey(restorePassphrase(), $kdf);
    $plaintext = json_encode(['format' => ControlPlaneKeyBundle::FORMAT, 'appUrl' => 'https://dash.example.com', 'env' => ['APP_KEY' => 'base64:abc'], 'files' => []]);

    return [
        RecoveryKey::seal($plaintext, $public, $kdf),
        RecoveryKey::seal($plaintext, $public, $kdf, ['run' => $run, 'databaseSnapshot' => $databaseSnapshot], RecoveryKey::macKey(restorePassphrase(), $kdf)),
    ];
}

beforeEach(function (): void {
    Backups::fakeEnvironment();
    config(['launchroom.restore' => [
        'endpoint' => 'https://s3.example.com', 'bucket' => 'launchroom-backups', 'prefix' => 'control-plane', 'region' => 'us-east-1',
        'access_key_id' => 'AKIA1', 'secret_access_key' => 'secret-2', 'repository_password' => 'repository-password-0123456789',
        'passphrase' => restorePassphrase(),
    ]]);
});

afterEach(function (): void {
    foreach (restoreDirs() as $dir) {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            is_dir($dir.'/'.$entry) ? @rmdir($dir.'/'.$entry) : unlink($dir.'/'.$entry);
        }

        @rmdir($dir);
    }
});

test('an authenticated bundle restores without confirmation', function (): void {
    [, $bound] = restoreBundles('bkr_one', '11111111'.str_repeat('b', 56));
    restoreRepository(['bkr_one' => $bound]);

    $this->artisan('launchroom:restore', ['--skip-database' => true, '--no-interaction' => true])
        ->expectsOutputToContain('keys decrypted')
        ->assertSuccessful();
});

test('an unauthenticated bundle is refused unless accepted explicitly', function (): void {
    [$legacy] = restoreBundles('bkr_old', '11111111'.str_repeat('b', 56));
    restoreRepository(['bkr_old' => $legacy]);

    $this->artisan('launchroom:restore', ['--skip-database' => true, '--no-interaction' => true])
        ->expectsOutputToContain('--accept-unauthenticated-bundle')
        ->assertFailed();

    $this->artisan('launchroom:restore', ['--skip-database' => true, '--no-interaction' => true, '--accept-unauthenticated-bundle' => true])
        ->expectsOutputToContain('keys decrypted')
        ->assertSuccessful();
});

test('an interactive restore asks before using an unauthenticated bundle', function (): void {
    [$legacy] = restoreBundles('bkr_old', '11111111'.str_repeat('b', 56));
    restoreRepository(['bkr_old' => $legacy]);

    $this->artisan('launchroom:restore', ['--skip-database' => true])
        ->expectsConfirmation('The key bundle of backup bkr_old predates authenticated bundles: its database snapshot can’t be checked against it, so anyone who could write to the bucket could have replaced either. Restore it anyway (only if you trust the bucket)?', 'no')
        ->assertFailed();
});

test('an unauthenticated bundle is refused while the repository holds authenticated ones, even when accepted', function (): void {
    [, $bound] = restoreBundles('bkr_genuine', '11111111'.str_repeat('b', 56));
    [$planted] = restoreBundles('bkr_planted', '22222222'.str_repeat('b', 56));
    restoreRepository(['bkr_genuine' => $bound, 'bkr_planted' => $planted]);

    // The planted run is the newest, so "latest" picks it.
    $this->artisan('launchroom:restore', ['--skip-database' => true, '--no-interaction' => true, '--accept-unauthenticated-bundle' => true])
        ->expectsOutputToContain('also has authenticated ones')
        ->assertFailed();
});

test('the dashboard health asks for the passphrase again while backups are written unauthenticated', function (): void {
    Projects::useTestKek();
    Backups::destination(null, User::factory()->create());
    InstanceSettings::current()->forceFill(['recovery_public_key' => 'x25519:'.base64_encode(random_bytes(32)), 'recovery_kit_confirmed_at' => now(), 'recovery_mac_key' => null])->save();

    $check = collect(resolve(ControlPlaneHealth::class)->checks())->firstWhere('id', 'recovery-kit');
    expect($check?->status->value)->toBe('warn')
        ->and($check?->summary)->toContain('recovery passphrase again');

    InstanceSettings::current()->forceFill(['recovery_mac_key' => base64_encode(random_bytes(32))])->save();
    expect(collect(resolve(ControlPlaneHealth::class)->checks())->firstWhere('id', 'recovery-kit')?->status->value)->toBe('ok');
});
