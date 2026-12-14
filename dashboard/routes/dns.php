<?php

declare(strict_types=1);

use App\Http\Controllers\Dns\DnsConnectionController;
use App\Http\Controllers\Dns\DnsSetupController;
use Illuminate\Support\Facades\Route;

/*
| Set up DNS (D156, docs/05 §5.1): the team's DNS provider token (Settings →
| DNS) and the diff-then-apply of A/AAAA/CNAME records for the team's own
| domains. Registered from bootstrap/app.php; web group here.
*/

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('settings/dns', [DnsConnectionController::class, 'edit'])->name('dns-settings.edit');
    Route::put('settings/dns/cloudflare', [DnsConnectionController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('dns-settings.update');
    Route::post('settings/dns/cloudflare/verify', [DnsConnectionController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->name('dns-settings.verify');
    Route::delete('settings/dns/cloudflare', [DnsConnectionController::class, 'destroy'])
        ->middleware('throttle:10,1')
        ->name('dns-settings.destroy');

    Route::post('dns/plan', [DnsSetupController::class, 'plan'])
        ->middleware('throttle:30,1')
        ->name('dns-setup.plan');
    Route::post('dns/apply', [DnsSetupController::class, 'apply'])
        ->middleware('throttle:10,1')
        ->name('dns-setup.apply');
});
