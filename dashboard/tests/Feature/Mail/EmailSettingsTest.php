<?php

declare(strict_types=1);

use App\Actions\Crypto\RotateKek;
use App\Contracts\DnsResolver;
use App\Contracts\SmtpProbe;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\DaemonFeature;
use App\Enums\External\SmtpProbeOutcome;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Mail\MailSettings;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\TestEmailNotification;
use App\Services\Alerts\FallbackWatchdog;
use App\Services\Crypto\Envelope;
use App\Services\Crypto\SecretKey;
use App\Services\Http\ResolvedTarget;
use App\Services\Http\UrlGuard;
use App\Services\Mail\GuardedSmtpTransport;
use App\Services\Mail\InstanceMail;
use App\Services\Mail\MailNotSent;
use App\Support\Auth\OutgoingMail;
use App\Support\SensitiveInput;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\Alerts;
use Tests\Support\Projects;

/*
| Settings → Email (D175): instance owners pick a provider; its key is
| sealed and never shown; the saved settings win over `.env`; mail goes out
| over HTTPS or a guarded SMTP connection.
*/

const ES_KEY = 're_never_shown_0123456789abcdef';

beforeEach(function (): void {
    Projects::useTestKek();
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return str_starts_with($hostname, 'internal.') ? ['10.0.0.5'] : ['93.184.216.34'];
        }
    });
    $this->probe = new class implements SmtpProbe
    {
        public SmtpProbeOutcome $answer = SmtpProbeOutcome::Accepted;

        public function probe(ResolvedTarget $target, bool $implicitTls, string $username, string $password): SmtpProbeOutcome
        {
            return $this->answer;
        }
    };
    app()->instance(SmtpProbe::class, $this->probe);
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->owner->forceFill(['is_instance_owner' => true, 'email' => 'mara@example.com'])->save();
});

/**
 * @param  array<string, string>  $values
 */
function esSave(object $test, string $provider, array $values, string $from = 'launchroom@example.com')
{
    return $test->actingAs($test->owner)->put(route('email-settings.update'), [
        'provider' => $provider, 'values' => $values, 'fromAddress' => $from, 'fromName' => 'Acme launchroom',
    ]);
}

function esFakeResend(): void
{
    Http::fake([
        'api.resend.com/domains' => Http::response(['data' => []]),
        'api.resend.com/emails' => Http::response(['id' => 'x']),
    ]);
}

test('only instance owners open and change email settings', function (string $method, string $route): void {
    $admin = memberOf($this->team, TeamRole::Owner);

    $this->actingAs($admin)->{$method}(route($route), $method === 'put' ? [
        'provider' => 'resend', 'values' => ['RESEND_API_KEY' => ES_KEY], 'fromAddress' => 'a@example.com', 'fromName' => 'x',
    ] : [])->assertForbidden();
})->with([['get', 'email-settings.edit'], ['put', 'email-settings.update'], ['delete', 'email-settings.destroy'], ['post', 'email-settings.test']]);

test('a provider is checked, sealed and never shown', function (): void {
    esFakeResend();
    expect(OutgoingMail::configured())->toBeFalse();

    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY])->assertSessionHasNoErrors()->assertRedirect();

    $settings = MailSettings::active();
    expect(OutgoingMail::configured())->toBeTrue()
        ->and(DB::table('mail_settings')->get()->toJson())->not->toContain(ES_KEY)
        ->and($settings?->toArray())->not->toHaveKeys(['secrets', 'wrapped_dek'])
        ->and(resolve(InstanceMail::class)->values($settings)['RESEND_API_KEY'])->toBe(ES_KEY)
        ->and(json_encode(AuditEvent::query()->where('action', 'instance.email_settings_updated')->sole()->meta))->not->toContain(ES_KEY);

    $page = $this->get(route('email-settings.edit'))->assertOk();
    expect($page->getContent())->not->toContain(ES_KEY);
    $page->assertInertia(fn ($inertia) => $inertia->component('settings/email')
        ->where('settings.provider', 'resend')
        ->where('settings.values', [])
        ->where('settings.lastCheck.message', 'Resend accepted the key.')
        ->where('environment', null)
        ->has('providers', 4));
});

test('values the provider refuses replace nothing', function (): void {
    esFakeResend();
    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);
    Http::swap(new Factory);
    Http::fake(['api.postmarkapp.com/server' => Http::response([], 401)]);

    esSave($this, 'postmark', ['POSTMARK_API_TOKEN' => 'wrong'])->assertSessionHasErrors('provider');

    expect(MailSettings::active()?->provider->value)->toBe('resend');
});

test('missing fields are named; an empty secret keeps the saved one', function (): void {
    esFakeResend();
    esSave($this, 'resend', [])->assertSessionHasErrors('values.RESEND_API_KEY');
    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);
    esSave($this, 'resend', ['RESEND_API_KEY' => ''], 'new@example.com')->assertSessionHasNoErrors();

    $settings = MailSettings::active();
    expect($settings?->from_address)->toBe('new@example.com')
        ->and(resolve(InstanceMail::class)->values($settings)['RESEND_API_KEY'])->toBe(ES_KEY);
});

test('a saved SMTP password is only used with the host, port and username it was saved for', function (string $field, string $other): void {
    $values = ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '2525', 'SMTP_USERNAME' => 'mara', 'SMTP_PASSWORD' => 'secret-password'];
    esSave($this, 'smtp', $values)->assertSessionHasNoErrors();
    $changed = [...$values, $field => $other];

    esSave($this, 'smtp', [...$changed, 'SMTP_PASSWORD' => ''])
        ->assertSessionHasErrors(['values.SMTP_PASSWORD' => 'Enter the password again. The stored one is only used with the host, port and username it was saved for.']);
    expect(MailSettings::active()?->settings)->toMatchArray(['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '2525', 'SMTP_USERNAME' => 'mara'])->not->toHaveKey('SMTP_PASSWORD');

    esSave($this, 'smtp', $changed)->assertSessionHasNoErrors();
    expect(MailSettings::active()?->settings)->toMatchArray([$field => $other]);
})->with([
    'host' => ['SMTP_HOST', 'smtp.evil.example'],
    'port' => ['SMTP_PORT', '465'],
    'username' => ['SMTP_USERNAME', 'someone-else'],
]);

test('changing only the sender keeps the saved SMTP password', function (): void {
    $values = ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '2525', 'SMTP_USERNAME' => 'mara', 'SMTP_PASSWORD' => 'secret-password'];
    esSave($this, 'smtp', $values)->assertSessionHasNoErrors();
    esSave($this, 'smtp', [...$values, 'SMTP_HOST' => 'SMTP.example.com', 'SMTP_PASSWORD' => ''], 'new@example.com')->assertSessionHasNoErrors();

    expect(resolve(InstanceMail::class)->values(MailSettings::active())['SMTP_PASSWORD'])->toBe('secret-password');
});

test('a blocked mail port and a private server are explained', function (): void {
    $values = ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '587', 'SMTP_USERNAME' => '', 'SMTP_PASSWORD' => ''];
    $this->probe->answer = SmtpProbeOutcome::Unreachable;

    esSave($this, 'smtp', $values)->assertSessionHasErrors(['provider' => 'Could not reach smtp.example.com on port 587. Many hosts block the mail ports 25, 465 and 587. Use port 2525 or 2587 if the mail server offers one.']);
    esSave($this, 'smtp', [...$values, 'SMTP_HOST' => 'internal.example.com'])->assertSessionHasErrors(['provider' => 'internal.example.com isn’t allowed: it must be reachable on the public internet.']);
});

test('the test email goes to the signed-in owner through the provider and says what happened', function (): void {
    esFakeResend();
    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);

    $this->post(route('email-settings.test'))->assertRedirect();

    expect(session('inertia.flash_data.emailTestResult'))->toMatchArray(['ok' => true]);
    Http::assertSent(static fn (HttpRequest $request): bool => $request->url() === 'https://api.resend.com/emails'
        && $request->hasHeader('Authorization', 'Bearer '.ES_KEY)
        && $request['from'] === '"Acme launchroom" <launchroom@example.com>'
        && $request['to'] === ['mara@example.com']
        && $request['subject'] === 'Test email from launchroom'
        && str_contains((string) $request['html'], 'This is a test email')
        && str_contains((string) $request['text'], 'This is a test email'));
});

test('a refused test shows the provider’s own words without the key', function (): void {
    Http::fake([
        'api.resend.com/domains' => Http::response(['data' => []]),
        'api.resend.com/emails' => Http::response(['message' => "The example.com domain is not verified.\n".ES_KEY], 403),
    ]);
    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);

    $this->post(route('email-settings.test'));

    expect(session('inertia.flash_data.emailTestResult'))->toBe(['ok' => false, 'message' => 'Resend refused the message: The example.com domain is not verified. …']);
});

test('without email there is nothing to test', function (): void {
    $this->actingAs($this->owner)->post(route('email-settings.test'))->assertSessionHasErrors('test');
});

test('Postmark and Amazon SES send over HTTPS too', function (): void {
    Http::fake([
        'api.postmarkapp.com/*' => Http::response(['ErrorCode' => 0]),
        'email.eu-west-1.amazonaws.com/*' => Http::response(['MessageId' => 'x']),
    ]);

    esSave($this, 'postmark', ['POSTMARK_API_TOKEN' => 'pm-token-0123456789'])->assertSessionHasNoErrors();
    $this->owner->notifyNow(new TestEmailNotification);
    Http::assertSent(static fn (HttpRequest $request): bool => $request->url() === 'https://api.postmarkapp.com/email'
        && $request->hasHeader('X-Postmark-Server-Token', 'pm-token-0123456789')
        && $request['To'] === 'mara@example.com');

    // The same process follows the change, like a queue worker.
    esSave($this, 'ses', ['AWS_REGION' => 'eu-west-1', 'AWS_ACCESS_KEY_ID' => 'AKIA0123456789ABCDEF', 'AWS_SECRET_ACCESS_KEY' => 'ses-secret-0123456789'])->assertSessionHasNoErrors();
    $this->owner->notifyNow(new TestEmailNotification);
    Http::assertSent(static fn (HttpRequest $request): bool => $request->url() === 'https://email.eu-west-1.amazonaws.com/v2/email/outbound-emails'
        && $request->header('Content-Type') === ['application/json']
        && str_contains($request->header('Authorization')[0], '/eu-west-1/ses/aws4_request, SignedHeaders=content-type;host;')
        && $request['Destination'] === ['ToAddresses' => ['mara@example.com']]
        && str_contains((string) base64_decode((string) $request['Content']['Raw']['Data'], true), 'Subject: Test email from launchroom'));
});

test('the dashboard wins over .env, and removing it brings .env back', function (): void {
    esFakeResend();
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'relay.example.com', 'mail.mailers.smtp.port' => 587, 'mail.mailers.smtp.password' => 'env-password', 'mail.from.address' => 'env@example.com']);

    $this->actingAs($this->owner)->get(route('email-settings.edit'))->assertInertia(fn ($page) => $page
        ->where('settings', null)
        ->where('environment', ['mailer' => 'smtp', 'server' => 'relay.example.com:587', 'fromAddress' => 'env@example.com']));

    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);
    expect((string) Mail::mailer()->getSymfonyTransport())->toBe('resend+api');

    $page = $this->get(route('email-settings.edit'))->assertInertia(fn ($inertia) => $inertia->where('settings.provider', 'resend')->has('environment'));
    expect($page->getContent())->not->toContain('env-password');

    $this->delete(route('email-settings.destroy'))->assertRedirect();
    expect(MailSettings::active())->toBeNull()
        ->and((string) Mail::mailer()->getSymfonyTransport())->toContain('relay.example.com')
        ->and(AuditEvent::query()->where('action', 'instance.email_settings_removed')->count())->toBe(1);
});

test('.env counts only with a mailer that sends; production never logs mail', function (): void {
    foreach (['array', 'log'] as $mailer) {
        config(['mail.default' => $mailer]);
        expect(OutgoingMail::configured())->toBeFalse();
    }

    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '']);
    expect(OutgoingMail::configured())->toBeFalse();

    config(['mail.default' => 'log']);
    app()->detectEnvironment(static fn (): string => 'production');
    expect((string) Mail::mailer()->getSymfonyTransport())->toBe('array');
});

test('the key survives a KEK rotation', function (): void {
    esFakeResend();
    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);
    $next = new Envelope(SecretKey::generate());

    resolve(RotateKek::class)->handle(resolve(Envelope::class), $next);
    app()->instance(Envelope::class, $next);

    expect(resolve(InstanceMail::class)->values(MailSettings::active())['RESEND_API_KEY'])->toBe(ES_KEY);
});

test('SMTP connects to the checked address, verifies the server’s name and requires TLS', function (): void {
    $transport = new GuardedSmtpTransport(resolve(UrlGuard::class), 'smtp.example.com', 587, 'mara', 'secret-password', 'launchroom.example.com');
    $smtp = $transport->transport(new ResolvedTarget('https://smtp.example.com:587', 'https', 'smtp.example.com', 587, '93.184.216.34'));
    $stream = $smtp->getStream();

    assert($stream instanceof SocketStream);
    expect($stream->getHost())->toBe('93.184.216.34')
        ->and($stream->getStreamOptions()['ssl'])->toMatchArray(['peer_name' => 'smtp.example.com', 'verify_peer' => true, 'verify_peer_name' => true])
        ->and($smtp->isTlsRequired())->toBeTrue()
        ->and($stream->isTLS())->toBeFalse()
        ->and(fn (): ?SentMessage => new GuardedSmtpTransport(resolve(UrlGuard::class), 'internal.example.com', 587, '', '', 'x')->send(new RawMessage('x')))
        ->toThrow(MailNotSent::class, 'public internet');
});

test('SMTP errors become one sentence without the login', function (): void {
    $say = static fn (TransportException $e, int $port = 465): string => MailNotSent::overSmtp($e, 'smtp.example.com', $port, ['secret-password'])->getMessage();

    expect($say(new TransportException('Connection could not be established with host "ssl://93.184.216.34:465": stream_socket_client(): Connection timed out')))->toContain('on port 465. Many hosts block')
        ->and($say(new TransportException('Connection could not be established with host "93.184.216.34:2525": refused'), 2525))->toBe('Could not reach smtp.example.com on port 2525.')
        ->and($say(new TransportException('Connection could not be established with host "ssl://1.2.3.4:465": SSL operation failed with code 1. certificate verify failed')))->toContain('TLS handshake')
        ->and($say(new TransportException('Failed to authenticate on SMTP server with username "mara" using…')))->toBe('smtp.example.com refused the username or password.')
        ->and($say(new UnexpectedResponseException('Expected response code "250" but got code "550", with message "550 5.7.1 Sender secret-password not allowed".')))->toBe('smtp.example.com refused the message: 550 5.7.1 Sender … not allowed');
});

test('the servers’ fallback notice uses the provider’s SMTP server on a port hosts leave open', function (): void {
    esFakeResend();
    $server = Server::factory()->online()->create(['team_id' => $this->team->id, 'is_control_plane' => true, 'daemon_features' => [DaemonFeature::Watchdog->value], 'sealing_public_key' => 'x25519:'.base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair()))]);
    $channel = Alerts::channel($this->team, $this->owner, AlertChannelKind::Email);
    $channel->forceFill(['fallback' => true])->save();

    expect(resolve(FallbackWatchdog::class)->smtpAvailable())->toBeFalse()
        ->and(resolve(FallbackWatchdog::class)->for($server)?->smtp)->toBeNull();

    esSave($this, 'resend', ['RESEND_API_KEY' => ES_KEY]);

    $spec = resolve(FallbackWatchdog::class)->for($server);
    expect($spec?->smtp)->toBe(['host' => 'smtp.resend.com', 'port' => 2587, 'from' => 'launchroom@example.com', 'to' => ['ops@example.com']])
        ->and($spec?->fallbackSecretSealed)->not->toBeNull()
        ->and(resolve(InstanceMail::class)->relay())->toMatchArray(['username' => 'resend', 'password' => ES_KEY]);
});

test('provider keys are never flashed as old input', function (): void {
    expect(SensitiveInput::except(['values' => ['RESEND_API_KEY' => ES_KEY, 'SMTP_PASSWORD' => 'x', 'SMTP_HOST' => 'h']]))->toBe(['values' => ['SMTP_HOST' => 'h']]);
});

test('notifications and members know whether email is set up', function (): void {
    $this->actingAs($this->owner)->get(route('team.edit'))->assertInertia(fn ($page) => $page->where('mailConfigured', false)->where('canSetUpEmail', true));
    $this->actingAs($this->owner)->get(route('notifications.edit'))->assertInertia(fn ($page) => $page->where('mailConfigured', false)->where('canSetUpEmail', true)->where('fallbackEmailAvailable', false));

    $admin = memberOf($this->team, TeamRole::Admin);
    assert($admin instanceof User);
    $this->actingAs($admin)->get(route('team.edit'))->assertInertia(fn ($page) => $page->where('canSetUpEmail', false));
});
