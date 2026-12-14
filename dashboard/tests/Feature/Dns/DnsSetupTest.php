<?php

declare(strict_types=1);

use App\Actions\Domains\AddDomain;
use App\Contracts\DnsResolver;
use App\Data\Audit\AuditActor;
use App\Data\Dns\DnsZoneData;
use App\Enums\AuditAction;
use App\Enums\Dns\DnsSetupOffer;
use App\Enums\DnsProvider;
use App\Enums\DomainKind;
use App\Enums\ServerRole;
use App\Enums\TeamRole;
use App\Jobs\Domains\VerifyDomainJob;
use App\Models\AuditEvent;
use App\Models\Dns\DnsConnection;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\Dns\DnsSetupOffers;
use App\Services\Crypto\SealedColumns;
use App\Services\Dns\Cloudflare\CloudflareDnsApi;
use App\Services\Ingress\DnsCredentials;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Projects;

/*
| Set up DNS (D156, docs/05 §5.1): a team's Cloudflare token, a diff before
| every change, only A/AAAA/CNAME records of the team's own names, against
| a faked Cloudflare API.
*/

const CF_TOKEN = 'cf-dns-SECRET-token-0123456789abcdef';
const CF_ZONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const CF_OTHER_ZONE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/**
 * Cloudflare's DNS API in memory: zones, records and the batches applied.
 */
final class FakeCloudflare
{
    /** @var array<string, array{id: string, type: string, name: string, content: string, proxied: bool, comment?: string|null, locked?: bool}> */
    public array $records = [];

    /** @var list<array<string, mixed>> */
    public array $batches = [];

    public int $next = 1;

    /** @var list<array{id: string, name: string, status: string}> */
    public array $zones = [
        ['id' => CF_ZONE, 'name' => 'example.com', 'status' => 'active'],
        ['id' => CF_OTHER_ZONE, 'name' => 'pending.dev', 'status' => 'pending'],
    ];

    public function add(string $type, string $name, string $content, bool $proxied = false, bool $locked = false): string
    {
        $id = str_pad(dechex($this->next++), 32, 'c', STR_PAD_LEFT);
        $this->records[$id] = ['id' => $id, 'type' => $type, 'name' => $name, 'content' => $content, 'proxied' => $proxied, 'locked' => $locked];

        return $id;
    }

    /**
     * @return list<array{string, string, string}> [type, name, content]
     */
    public function summary(): array
    {
        $out = array_map(static fn (array $record): array => [$record['type'], $record['name'], $record['content']], array_values($this->records));
        sort($out);

        return $out;
    }

    public function install(): void
    {
        Http::fake(function (Request $request) {
            if (($request->header('Authorization')[0] ?? '') !== 'Bearer '.CF_TOKEN) {
                return Http::response(['success' => false, 'errors' => [['message' => 'Invalid API Token']]], 401);
            }

            $url = parse_url($request->url());
            $path = substr($url['path'] ?? '', strlen('/client/v4'));
            parse_str($url['query'] ?? '', $query);

            if (($url['host'] ?? '') !== 'api.cloudflare.com') {
                return Http::response('', 404);
            }

            if ($path === '/user/tokens/verify') {
                return Http::response(['success' => true, 'result' => ['status' => 'active']]);
            }

            if ($path === '/zones') {
                return Http::response(['success' => true, 'result' => $this->zones, 'result_info' => ['page' => 1, 'total_pages' => 1]]);
            }

            if (preg_match('#^/zones/([a-f0-9]{32})/dns_records$#', $path, $m) === 1) {
                $records = array_values(array_filter($this->records, static fn (array $record): bool => (! isset($query['name']) || $record['name'] === $query['name']) && (! isset($query['type']) || $record['type'] === $query['type'])));

                return Http::response(['success' => true, 'result' => $m[1] === CF_ZONE ? $records : []]);
            }

            if (preg_match('#^/zones/([a-f0-9]{32})/dns_records/batch$#', $path) === 1 && $request->method() === 'POST') {
                $body = $request->data();
                $this->batches[] = $body;

                foreach ($body['deletes'] ?? [] as $delete) {
                    unset($this->records[$delete['id']]);
                }

                foreach ($body['patches'] ?? [] as $patch) {
                    $this->records[$patch['id']] = [...$this->records[$patch['id']], ...$patch];
                }

                foreach ($body['posts'] ?? [] as $post) {
                    $id = $this->add($post['type'], $post['name'], $post['content'], $post['proxied']);
                    $this->records[$id]['comment'] = $post['comment'];
                }

                return Http::response(['success' => true, 'result' => []]);
            }

            return Http::response(['success' => false], 404);
        });
    }
}

function dnsSetupInstance(Team $team): ServiceInstance
{
    $project = Projects::create($team, 'shop-'.bin2hex(random_bytes(3)));
    $web = Projects::image($project);
    $instance = ServiceInstance::query()->where('service_id', $web->id)->where('environment_id', $project->production()->sole()->id)->sole();
    Domain::query()->where('service_instance_id', $instance->id)->where('kind', DomainKind::Generated->value)->delete();
    Domain::query()->create([
        'team_id' => $team->id,
        'service_instance_id' => $instance->id,
        'hostname' => 'web-production.'.$project->slug.'.apps.example.com',
        'kind' => DomainKind::Generated,
    ]);

    return $instance;
}

function dnsConnect(mixed $test, ?string $token = CF_TOKEN): void
{
    $test->actingAs($test->owner)
        ->put(route('dns-settings.update'), ['token' => $token])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
}

/**
 * @param  list<string>  $domains
 * @return array<string, mixed>
 */
function dnsPlan(mixed $test, array $domains, ?bool $proxied = null): array
{
    return $test->actingAs($test->owner)
        ->postJson(route('dns-setup.plan'), ['domains' => $domains, 'proxied' => $proxied])
        ->assertOk()
        ->json();
}

beforeEach(function (): void {
    Projects::useTestKek();
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return ['104.16.132.229'];
        }
    });
    config(['inertia.ssr.enabled' => false]);
    Http::preventStrayRequests();
    Queue::fake();
    InstanceSettings::current()->forceFill(['apps_domain' => 'apps.example.com'])->save();
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Server::factory()->online()->create([
        'team_id' => $this->team->id,
        'roles' => [ServerRole::Edge, ServerRole::Runtime],
        'is_control_plane' => true,
        'public_ipv4' => '93.184.216.34',
        'public_ipv6' => '2001:db8::34',
    ]);
    $this->cf = new FakeCloudflare;
    $this->cf->install();
    $this->instance = dnsSetupInstance($this->team);
});

test('owners connect Cloudflare: verified read-only, sealed, audited with the zones and never rendered', function (): void {
    Log::spy();
    dnsConnect($this);

    $connection = DnsConnection::query()->sole();

    expect($connection->team_id)->toBe($this->team->id)
        ->and($connection->provider)->toBe(DnsProvider::Cloudflare)
        ->and($connection->token)->not->toContain(CF_TOKEN)
        ->and(resolve(SealedColumns::class)->reveal($connection, 'token'))->toBe(CF_TOKEN)
        ->and($connection->toJson())->not->toContain(CF_TOKEN)->not->toContain($connection->token)
        ->and(array_map(static fn (DnsZoneData $zone): string => $zone->name, $connection->zoneList()))->toBe(['example.com', 'pending.dev'])
        ->and($this->cf->batches)->toBe([]);

    $audit = AuditEvent::query()->where('action', AuditAction::DnsConnectionSaved->value)->sole();
    expect(json_encode($audit->meta))->toContain('example.com')->not->toContain(CF_TOKEN);

    $this->actingAs($this->owner)->get(route('dns-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('settings/dns')
            ->where('cloudflare.zones', ['example.com', 'pending.dev'])
            ->where('canManage', true)
            ->where('tokenUrl', CloudflareDnsApi::tokenUrl()));
    expect($this->get(route('dns-settings.edit'))->getContent())->not->toContain(CF_TOKEN);

    Log::shouldNotHaveReceived('info', [Mockery::on(static fn ($message): bool => str_contains((string) $message, CF_TOKEN))]);
});

test('the token link asks for Zone Read and DNS Edit only', function (): void {
    $url = CloudflareDnsApi::tokenUrl();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://dash.cloudflare.com/profile/api-tokens?')
        ->and(json_decode($query['permissionGroupKeys'], true))->toBe([['key' => 'zone', 'type' => 'read'], ['key' => 'dns', 'type' => 'edit']])
        ->and($query['zoneId'])->toBe('all');
});

test('a token Cloudflare rejects is not saved', function (): void {
    $this->actingAs($this->owner)
        ->put(route('dns-settings.update'), ['token' => 'not-the-right-token-at-all-000'])
        ->assertSessionHasErrors(['token' => 'Cloudflare rejected the token. Create a new one with the link above and paste it.']);

    expect(DnsConnection::query()->count())->toBe(0);
});

test('only owners and admins connect, use and remove the connection', function (TeamRole $role, bool $allowed): void {
    $member = memberOf($this->team, $role);
    $put = $this->actingAs($member)->put(route('dns-settings.update'), ['token' => CF_TOKEN]);
    $allowed ? $put->assertSessionHasNoErrors() : $put->assertForbidden();

    if (! $allowed) {
        dnsConnect($this);
    }

    $domain = resolve(AddDomain::class)->handle($this->instance, 'shop.example.com', AuditActor::system());
    $plan = $this->actingAs($member)->postJson(route('dns-setup.plan'), ['domains' => [$domain->public_id]]);
    $allowed ? $plan->assertOk() : $plan->assertForbidden();

    if (! $allowed) {
        $this->actingAs($member)
            ->postJson(route('dns-setup.apply'), ['domains' => [$domain->public_id], 'proxied' => false, 'fingerprint' => str_repeat('a', 64)])
            ->assertForbidden();
        expect($this->cf->batches)->toBe([]);
    }

    $this->actingAs($member)->delete(route('dns-settings.destroy'))->{$allowed ? 'assertRedirect' : 'assertForbidden'}();
})->with([
    'owner' => [TeamRole::Owner, true],
    'admin' => [TeamRole::Admin, true],
    'developer' => [TeamRole::Developer, false],
    'viewer' => [TeamRole::Viewer, false],
]);

test('an instance owner can copy the certificate token instead of pasting one', function (): void {
    resolve(DnsCredentials::class)->put(['token' => CF_TOKEN]);
    InstanceSettings::current()->forceFill(['dns_provider' => DnsProvider::Cloudflare])->save();
    $admin = memberOf($this->team, TeamRole::Admin);

    $this->actingAs($admin)->put(route('dns-settings.update'), ['useCertificateToken' => true])->assertSessionHasErrors('token');

    $this->owner->forceFill(['is_instance_owner' => true])->save();
    $this->actingAs($this->owner)->put(route('dns-settings.update'), ['useCertificateToken' => true])->assertSessionHasNoErrors();

    expect(resolve(SealedColumns::class)->reveal(DnsConnection::query()->sole(), 'token'))->toBe(CF_TOKEN);
});

test('the plan shows the diff and Apply writes exactly it, then checks DNS again', function (): void {
    dnsConnect($this);
    $domain = resolve(AddDomain::class)->handle($this->instance, 'shop.example.com', AuditActor::system());
    $oldA = $this->cf->add('A', 'shop.example.com', '203.0.113.9');
    $this->cf->add('TXT', 'example.com', 'v=spf1 -all');
    $this->cf->add('MX', 'example.com', 'mx.mail.test');
    $generated = Domain::query()->where('service_instance_id', $this->instance->id)->where('kind', DomainKind::Generated->value)->value('hostname');

    $plan = dnsPlan($this, [$domain->public_id]);

    expect($plan['proxied'])->toBeFalse()
        ->and($plan['changeCount'])->toBe(2)
        ->and($plan['hosts'][0]['hostname'])->toBe('shop.example.com')
        ->and($plan['hosts'][0]['changes'])->toBe([
            ['change' => 'remove', 'type' => 'A', 'name' => 'shop.example.com', 'from' => '203.0.113.9', 'to' => null, 'proxied' => false],
            ['change' => 'add', 'type' => 'CNAME', 'name' => 'shop.example.com', 'from' => null, 'to' => $generated, 'proxied' => false],
        ])
        ->and($this->cf->batches)->toBe([]);

    $this->actingAs($this->owner)
        ->postJson(route('dns-setup.apply'), ['domains' => [$domain->public_id], 'proxied' => false, 'fingerprint' => $plan['fingerprint']])
        ->assertOk();

    expect($this->cf->batches)->toHaveCount(1)
        ->and($this->cf->batches[0]['deletes'])->toBe([['id' => $oldA]])
        ->and($this->cf->batches[0]['posts'])->toBe([['type' => 'CNAME', 'name' => 'shop.example.com', 'content' => $generated, 'proxied' => false, 'comment' => 'launchroom: '.$domain->public_id, 'ttl' => 1]])
        ->and($this->cf->summary())->toBe([
            ['CNAME', 'shop.example.com', $generated],
            ['MX', 'example.com', 'mx.mail.test'],
            ['TXT', 'example.com', 'v=spf1 -all'],
        ]);

    $audit = AuditEvent::query()->where('action', AuditAction::DomainDnsRecordsApplied->value)->sole();
    expect($audit->meta['records'])->toBe(['remove A shop.example.com', 'add CNAME shop.example.com'])
        ->and(json_encode($audit->meta))->not->toContain('mx.mail.test')->not->toContain(CF_TOKEN);
    Queue::assertPushed(VerifyDomainJob::class, fn (VerifyDomainJob $job): bool => $job->domainId === $domain->id);

    // Nothing left to do: a second plan is all "keep".
    expect(dnsPlan($this, [$domain->public_id])['changeCount'])->toBe(0);
});

test('an apex with a www redirect gets A/AAAA at the apex and a CNAME for www, never touching mail', function (): void {
    dnsConnect($this);
    $domain = resolve(AddDomain::class)->handle($this->instance, 'example.com', AuditActor::system(), withWww: true);
    $this->cf->add('MX', 'example.com', 'mx.mail.test');

    $plan = dnsPlan($this, [$domain->public_id]);
    $hosts = collect($plan['hosts'])->keyBy('hostname');

    expect($hosts->keys()->all())->toBe(['example.com', 'www.example.com'])
        ->and(collect($hosts['example.com']['changes'])->map(fn (array $c): string => "{$c['change']} {$c['type']} {$c['to']}")->all())->toBe(['add A 93.184.216.34', 'add AAAA 2001:db8::34'])
        ->and($hosts['example.com']['untouched'])->toBe(['MX mx.mail.test'])
        ->and($hosts['www.example.com']['changes'][0]['type'])->toBe('CNAME');

    $this->actingAs($this->owner)
        ->postJson(route('dns-setup.apply'), ['domains' => [$domain->public_id], 'proxied' => false, 'fingerprint' => $plan['fingerprint']])
        ->assertOk();

    expect(collect($this->cf->summary())->where(0, 'MX')->values()->all())->toBe([['MX', 'example.com', 'mx.mail.test']]);
});

test('Through Cloudflare: the default follows existing proxied records, and the toggle changes the proxy', function (): void {
    dnsConnect($this);
    $domain = resolve(AddDomain::class)->handle($this->instance, 'example.com', AuditActor::system());
    $this->cf->add('A', 'example.com', '93.184.216.34', proxied: true);

    $plan = dnsPlan($this, [$domain->public_id]);
    expect($plan['proxied'])->toBeTrue()
        ->and(collect($plan['hosts'][0]['changes'])->pluck('change')->all())->toBe(['add', 'keep']);

    $off = dnsPlan($this, [$domain->public_id], proxied: false);
    expect(collect($off['hosts'][0]['changes'])->pluck('change')->all())->toBe(['proxy', 'add'])
        ->and($off['fingerprint'])->not->toBe($plan['fingerprint']);
});

test('refused: mail uses the name whose address would change', function (): void {
    dnsConnect($this);
    $domain = resolve(AddDomain::class)->handle($this->instance, 'example.com', AuditActor::system());
    $this->cf->add('A', 'example.com', '203.0.113.9');
    $this->cf->add('MX', 'example.com', 'example.com');

    $plan = dnsPlan($this, [$domain->public_id]);

    expect($plan['hosts'][0]['refusal'])->toContain('The MX record of example.com points at example.com')
        ->and($plan['changeCount'])->toBe(0);

    $this->actingAs($this->owner)
        ->postJson(route('dns-setup.apply'), ['domains' => [$domain->public_id], 'proxied' => false, 'fingerprint' => $plan['fingerprint']])
        ->assertOk();

    expect($this->cf->batches)->toBe([]);
});

test('refused: a zone the token doesn’t cover, or one Cloudflare doesn’t serve yet', function (): void {
    dnsConnect($this);
    $other = resolve(AddDomain::class)->handle($this->instance, 'shop.other.org', AuditActor::system());
    $pending = resolve(AddDomain::class)->handle($this->instance, 'app.pending.dev', AuditActor::system());

    $hosts = collect(dnsPlan($this, [$other->public_id, $pending->public_id])['hosts'])->keyBy('hostname');

    expect($hosts['shop.other.org']['refusal'])->toContain('can’t change DNS for shop.other.org')
        ->and($hosts['app.pending.dev']['refusal'])->toContain('isn’t active');
});

test('Apply refuses when the records changed since the plan', function (): void {
    dnsConnect($this);
    $domain = resolve(AddDomain::class)->handle($this->instance, 'shop.example.com', AuditActor::system());
    $plan = dnsPlan($this, [$domain->public_id]);
    $this->cf->add('A', 'shop.example.com', '203.0.113.50');

    $this->actingAs($this->owner)
        ->postJson(route('dns-setup.apply'), ['domains' => [$domain->public_id], 'proxied' => false, 'fingerprint' => $plan['fingerprint']])
        ->assertStatus(409)
        ->assertJsonPath('message', 'The records at Cloudflare changed since you looked. Review the changes again.');

    expect($this->cf->batches)->toBe([]);
});

test('domains of another team are refused', function (): void {
    dnsConnect($this);
    $foreign = resolve(AddDomain::class)->handle(dnsSetupInstance(Team::factory()->create()), 'shop.example.com', AuditActor::system());

    $this->actingAs($this->owner)
        ->postJson(route('dns-setup.plan'), ['domains' => [$foreign->public_id]])
        ->assertStatus(422);

    expect($this->cf->batches)->toBe([]);
});

test('someone outside the team can neither plan nor apply with its connection', function (): void {
    dnsConnect($this);
    $domain = resolve(AddDomain::class)->handle($this->instance, 'shop.example.com', AuditActor::system());
    $outsider = User::factory()->create()->fresh();

    $this->actingAs($outsider)->postJson(route('dns-setup.plan'), ['domains' => [$domain->public_id]])->assertNotFound();
    $this->actingAs($outsider)
        ->postJson(route('dns-setup.apply'), ['domains' => [$domain->public_id], 'proxied' => false, 'fingerprint' => str_repeat('a', 64)])
        ->assertNotFound();

    expect($this->cf->batches)->toBe([]);
});

test('Set up DNS for several domains: one plan, one batch per zone', function (): void {
    dnsConnect($this);
    $ids = collect(['a.example.com', 'b.example.com', 'c.example.com', 'd.example.com'])
        ->map(fn (string $host): string => resolve(AddDomain::class)->handle($this->instance, $host, AuditActor::system())->public_id)
        ->all();

    $plan = dnsPlan($this, $ids);
    expect($plan['changeCount'])->toBe(4);

    $this->actingAs($this->owner)
        ->postJson(route('dns-setup.apply'), ['domains' => $ids, 'proxied' => false, 'fingerprint' => $plan['fingerprint']])
        ->assertOk();

    expect($this->cf->batches)->toHaveCount(1)
        ->and($this->cf->batches[0]['posts'])->toHaveCount(4);
});

test('the domain card offers Set up DNS when the token covers the zone, Connect when the zone is at Cloudflare', function (): void {
    $domain = resolve(AddDomain::class)->handle($this->instance, 'shop.example.com', AuditActor::system());
    $domain->forceFill(['verification' => ['status' => 'missing', 'hostname' => 'shop.example.com', 'addresses' => [], 'expected' => [], 'cname' => null, 'message' => '', 'checkedAt' => now()->toIso8601ZuluString(), 'zone' => 'example.com', 'provider' => 'cloudflare']])->save();
    $offers = fn (mixed $user = null): ?DnsSetupOffer => DnsSetupOffers::for($this->team->id, $user ?? $this->owner)->offer($domain->refresh());

    expect($offers()?->value)->toBe('connect')
        ->and($offers(memberOf($this->team, TeamRole::Developer)))->toBeNull();

    dnsConnect($this);
    expect($offers()?->value)->toBe('ready');
});
