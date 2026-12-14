<?php

declare(strict_types=1);

namespace App\Services\External;

use App\Contracts\SmtpProbe;
use App\Enums\External\SmtpProbeOutcome;
use App\Services\Http\ResolvedTarget;
use SensitiveParameter;

/**
 * The SMTP login of an external service's check (D159) over a PHP stream:
 * TCP to the vetted IP (never a second DNS lookup), TLS verified against
 * the system roots for the host name people entered, STARTTLS before any
 * password, AUTH PLAIN or LOGIN, then QUIT. No MAIL FROM, no RCPT, no DATA.
 */
final class StreamSmtpProbe implements SmtpProbe
{
    private const int TIMEOUT_SECONDS = 10;

    /** Longest reply read (bytes), so a hostile server can't stream forever. */
    private const int MAX_REPLY = 16 * 1024;

    public function probe(ResolvedTarget $target, bool $implicitTls, string $username, #[SensitiveParameter] string $password): SmtpProbeOutcome
    {
        $ip = str_contains($target->ip, ':') ? "[{$target->ip}]" : $target->ip;
        $context = stream_context_create(['ssl' => [
            'peer_name' => $target->host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
        ]]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(($implicitTls ? 'tls' : 'tcp')."://{$ip}:{$target->port}", $errno, $errstr, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            return $implicitTls && $errno === 0 ? SmtpProbeOutcome::TlsFailed : SmtpProbeOutcome::Unreachable;
        }

        stream_set_timeout($socket, self::TIMEOUT_SECONDS);

        try {
            if ($this->code($this->reply($socket)) !== 220) {
                return SmtpProbeOutcome::Unreachable;
            }

            $ehlo = $this->command($socket, 'EHLO launchroom');

            if ($this->code($ehlo) !== 250) {
                return SmtpProbeOutcome::Unreachable;
            }

            if (! $implicitTls) {
                if (preg_match('/^250[ -]STARTTLS\b/mi', $ehlo) !== 1) {
                    return SmtpProbeOutcome::NoTls;
                }

                if ($this->code($this->command($socket, 'STARTTLS')) !== 220) {
                    return SmtpProbeOutcome::NoTls;
                }

                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    return SmtpProbeOutcome::TlsFailed;
                }

                $ehlo = $this->command($socket, 'EHLO launchroom');

                if ($this->code($ehlo) !== 250) {
                    return SmtpProbeOutcome::Unreachable;
                }
            }

            if ($username === '') {
                return SmtpProbeOutcome::Reachable;
            }

            $mechanisms = preg_match('/^250[ -]AUTH[ =](.*)$/mi', $ehlo, $m) === 1 ? strtoupper($m[1]) : '';

            if (str_contains($mechanisms, 'PLAIN')) {
                $code = $this->code($this->command($socket, 'AUTH PLAIN '.base64_encode("\0{$username}\0{$password}")));
            } elseif (str_contains($mechanisms, 'LOGIN')) {
                $code = $this->code($this->command($socket, 'AUTH LOGIN'));
                $code = $code === 334 ? $this->code($this->command($socket, base64_encode($username))) : $code;
                $code = $code === 334 ? $this->code($this->command($socket, base64_encode($password))) : $code;
            } else {
                return SmtpProbeOutcome::NoAuth;
            }

            return match (true) {
                $code === 235 => SmtpProbeOutcome::Accepted,
                $code >= 500 && $code < 600 => SmtpProbeOutcome::Refused,
                default => SmtpProbeOutcome::Unreachable,
            };
        } finally {
            @fwrite($socket, "QUIT\r\n");
            @fclose($socket);
        }
    }

    /**
     * @param  resource  $socket
     */
    private function command($socket, #[SensitiveParameter] string $line): string
    {
        if (@fwrite($socket, $line."\r\n") === false) {
            return '';
        }

        return $this->reply($socket);
    }

    /**
     * A whole reply: lines `250-…` until `250 …`.
     *
     * @param  resource  $socket
     */
    private function reply($socket): string
    {
        $reply = '';

        while (strlen($reply) < self::MAX_REPLY) {
            $line = fgets($socket, 1024);

            if ($line === false) {
                break;
            }

            $reply .= $line;

            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        return $reply;
    }

    private function code(string $reply): int
    {
        return preg_match('/^(\d{3})/', $reply, $m) === 1 ? (int) $m[1] : 0;
    }
}
