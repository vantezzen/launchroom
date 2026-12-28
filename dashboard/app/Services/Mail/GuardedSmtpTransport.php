<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\ResolvedTarget;
use App\Services\Http\UrlGuard;
use SensitiveParameter;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * SMTP to the server an owner entered in Settings → Email (D175), with the
 * rules of the read-only check (StreamSmtpProbe): public addresses only,
 * connected to the vetted IP (no second DNS lookup), TLS from the start on
 * 465 and STARTTLS required on every other port.
 */
final readonly class GuardedSmtpTransport implements TransportInterface
{
    private const float TIMEOUT_SECONDS = 15;

    public function __construct(
        private UrlGuard $guard,
        private string $host,
        private int $port,
        private string $username,
        #[SensitiveParameter]
        private string $password,
        private string $localDomain,
    ) {}

    public function __toString(): string
    {
        return "smtp://{$this->host}:{$this->port}";
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            // The guard speaks URLs: the scheme only carries the host and port here.
            $target = $this->guard->check("https://{$this->host}:{$this->port}");
        } catch (UnsafeUrl) {
            throw new MailNotSent("{$this->host} isn’t allowed: it must be reachable on the public internet.");
        }

        $transport = $this->transport($target);

        try {
            return $transport->send($message, $envelope);
        } catch (TransportExceptionInterface $e) {
            throw MailNotSent::overSmtp($e, $this->host, $this->port, ['username' => $this->username, 'password' => $this->password]);
        } finally {
            $transport->stop();
        }
    }

    public function transport(ResolvedTarget $target): EsmtpTransport
    {
        $implicitTls = $this->port === 465;
        $stream = new SocketStream;
        $stream->setTimeout(self::TIMEOUT_SECONDS);
        $stream->setStreamOptions(['ssl' => [
            'peer_name' => $target->host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);

        $transport = new EsmtpTransport(str_contains($target->ip, ':') ? "[{$target->ip}]" : $target->ip, $target->port, $implicitTls, stream: $stream);
        $transport->setAutoTls(true);
        $transport->setRequireTls(true);
        $transport->setLocalDomain($this->localDomain);

        if ($this->username !== '') {
            $transport->setUsername($this->username);
            $transport->setPassword($this->password);
        }

        return $transport;
    }
}
