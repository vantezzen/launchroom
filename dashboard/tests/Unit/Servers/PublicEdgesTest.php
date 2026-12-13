<?php

declare(strict_types=1);

use App\Models\Server;
use App\Support\Servers\PublicEdges;

/*
| D151: DNS records, the domain card and generated sslip.io names point at
| edges the internet reaches; a hidden one (behind NAT, failed check) only
| when no other edge exists.
*/

function edgeWith(string $name, ?bool $behindNat, ?bool $reachable): Server
{
    return new Server()->forceFill(['name' => $name, 'behind_nat' => $behindNat, 'public_reachable' => $reachable]);
}

test('hidden edges are left out while another edge can serve', function (): void {
    $edges = collect([edgeWith('home', true, false), edgeWith('vps', null, null), edgeWith('nat-forwarded', true, true)]);

    expect(PublicEdges::prefer($edges)->pluck('name')->all())->toBe(['vps', 'nat-forwarded']);
});

test('when every edge is hidden they all stay, so the page explains instead of showing nothing', function (): void {
    $edges = collect([edgeWith('home-1', true, false), edgeWith('home-2', true, false)]);

    expect(PublicEdges::prefer($edges)->pluck('name')->all())->toBe(['home-1', 'home-2']);
});

test('an edge not checked yet or not behind NAT is never hidden', function (?bool $behindNat, ?bool $reachable): void {
    expect(edgeWith('x', $behindNat, $reachable)->isHiddenFromInternet())->toBeFalse();
})->with([
    'never reported' => [null, null],
    'behind NAT, not checked yet' => [true, null],
    'behind NAT, reachable (port forward)' => [true, true],
    'public address on an interface, check failed (not checked in practice)' => [false, false],
]);
