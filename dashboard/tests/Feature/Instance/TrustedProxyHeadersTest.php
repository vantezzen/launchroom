<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * The edge sets X-Forwarded-For/-Host/-Proto and deletes X-Forwarded-Port,
 * -Prefix and Forwarded (docs/05 §4). The dashboard trusts only the three
 * the edge resolves, so a client's port or prefix never ends up in a
 * generated URL such as a password reset link (INGRESS-3).
 */

beforeEach(function (): void {
    Route::get('/__test/proxy-probe', fn (Request $request): array => [
        'url' => url('/reset-password/token'),
        'port' => $request->getPort(),
        'scheme' => $request->getScheme(),
        'ip' => $request->ip(),
    ]);
});

it('ignores a client X-Forwarded-Port and X-Forwarded-Prefix from a trusted proxy', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
        ->get('http://dash.example.com/__test/proxy-probe', [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'dash.example.com',
            'X-Forwarded-Port' => '4444',
            'X-Forwarded-Prefix' => '/x',
        ])
        ->assertOk()
        ->assertJson([
            'url' => 'https://dash.example.com/reset-password/token',
            'port' => 443,
            'scheme' => 'https',
            'ip' => '203.0.113.9',
        ]);
});

it('keeps the port the edge puts into X-Forwarded-Host', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
        ->get('http://dash.example.com/__test/proxy-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'dash.localhost:8443',
        ])
        ->assertOk()
        ->assertJson(['url' => 'https://dash.localhost:8443/reset-password/token', 'port' => 8443]);
});
