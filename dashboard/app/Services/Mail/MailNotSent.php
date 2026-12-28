<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Support\Mail\SmtpPorts;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/**
 * A mail the provider or SMTP server didn't take. The message is one
 * sentence for people, free of keys and passwords, and never carries the
 * original exception: Symfony's holds the SMTP dialogue with the login.
 */
final class MailNotSent extends RuntimeException
{
    /**
     * $reply is text from outside: one line, short, without the secrets.
     *
     * @param  array<array-key, string>  $secrets
     */
    public static function refused(string $by, string $reply, #[SensitiveParameter] array $secrets = []): self
    {
        $secrets = array_filter($secrets, static fn (string $secret): bool => strlen($secret) >= 6);
        $reply = str_replace([...array_values($secrets), ...array_map(base64_encode(...), array_values($secrets))], '…', $reply);
        $reply = trim((string) preg_replace('/[\x00-\x20\x7F]+/', ' ', mb_scrub($reply)));

        return new self($reply === '' ? "{$by} refused the message." : "{$by} refused the message: ".mb_substr($reply, 0, 300));
    }

    /**
     * What Symfony's SMTP client says, as one sentence without the dialogue.
     *
     * @param  array<array-key, string>  $secrets
     */
    public static function overSmtp(TransportExceptionInterface $e, string $host, int $port, #[SensitiveParameter] array $secrets = []): self
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'Failed to authenticate') => new self("{$host} refused the username or password."),
            str_contains($message, 'Failed to find an authenticator') => new self("{$host} offers no login launchroom speaks."),
            str_contains($message, 'TLS required') => new self("{$host} offers no TLS on port {$port}. Use 465, or a port with STARTTLS."),
            // The connection error names "ssl://…" as the address, so only OpenSSL's own words count.
            preg_match('/SSL operation|OpenSSL|certificate|enable crypto|connect with STARTTLS/i', $message) === 1 => new self("The TLS handshake with {$host} failed (certificate or protocol)."),
            $e instanceof UnexpectedResponseException => self::refused($host, preg_match('/with message "(.*)"\.?$/s', $message, $match) === 1 ? $match[1] : '', $secrets),
            default => new self(SmtpPorts::unreachable($host, $port)),
        };
    }
}
