<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\Mail\MailProvider;
use App\Services\Http\SafeHttpClient;
use App\Support\S3\SigV4;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use LogicException;
use SensitiveParameter;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;
use Throwable;

/**
 * Sends through a provider's HTTPS API (D175), because many hosts block
 * the SMTP ports. Requests go through SafeHttpClient (docs/09 R5).
 *
 * - Resend: `POST https://api.resend.com/emails`
 * - Postmark: `POST https://api.postmarkapp.com/email`
 * - Amazon SES: `POST /v2/email/outbound-emails` with the raw message
 */
final class ProviderApiTransport extends AbstractTransport
{
    /**
     * @param  array<string, string>  $values  the preset's fields
     */
    public function __construct(
        private readonly MailProvider $provider,
        #[SensitiveParameter]
        private readonly array $values,
        private readonly SafeHttpClient $http,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return $this->provider->value.'+api';
    }

    protected function doSend(SentMessage $message): void
    {
        try {
            $response = match ($this->provider) {
                MailProvider::Resend => $this->resend($this->email($message)),
                MailProvider::Postmark => $this->postmark($this->email($message)),
                MailProvider::Ses => $this->ses($message),
                MailProvider::Smtp => throw new LogicException('SMTP has no API.'),
            };
        } catch (LogicException $e) {
            throw $e;
        } catch (Throwable) {
            throw new MailNotSent("Could not reach {$this->provider->label()}. Try again in a moment.");
        }

        if (! $response->successful()) {
            throw MailNotSent::refused($this->provider->label(), $this->reason($response), $this->values);
        }
    }

    private function resend(Email $email): Response
    {
        return $this->http->postJson('https://api.resend.com/emails', array_filter([
            'from' => $this->addresses($email->getFrom())[0] ?? '',
            'to' => $this->addresses($email->getTo()),
            'cc' => $this->addresses($email->getCc()),
            'bcc' => $this->addresses($email->getBcc()),
            'reply_to' => $this->addresses($email->getReplyTo()),
            'subject' => (string) $email->getSubject(),
            'html' => $this->body($email->getHtmlBody()),
            'text' => $this->body($email->getTextBody()),
        ]), ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->value('RESEND_API_KEY')]);
    }

    private function postmark(Email $email): Response
    {
        return $this->http->postJson('https://api.postmarkapp.com/email', array_filter([
            'From' => $this->addresses($email->getFrom())[0] ?? '',
            'To' => implode(',', $this->addresses($email->getTo())),
            'Cc' => implode(',', $this->addresses($email->getCc())),
            'Bcc' => implode(',', $this->addresses($email->getBcc())),
            'ReplyTo' => implode(',', $this->addresses($email->getReplyTo())),
            'Subject' => (string) $email->getSubject(),
            'HtmlBody' => $this->body($email->getHtmlBody()),
            'TextBody' => $this->body($email->getTextBody()),
        ]), ['Accept' => 'application/json', 'X-Postmark-Server-Token' => $this->value('POSTMARK_API_TOKEN')]);
    }

    private function ses(SentMessage $message): Response
    {
        $region = strtolower($this->value('AWS_REGION'));
        $host = "email.{$region}.amazonaws.com";
        $path = '/v2/email/outbound-emails';
        $envelope = $message->getEnvelope();
        $body = json_encode([
            'FromEmailAddress' => $envelope->getSender()->toString(),
            'Destination' => ['ToAddresses' => array_map(static fn (Address $to): string => $to->getEncodedAddress(), $envelope->getRecipients())],
            'Content' => ['Raw' => ['Data' => base64_encode($message->toString())]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $headers = SigV4::sign('POST', $host, $path, [], ['content-type' => 'application/json'], hash('sha256', $body), $region, $this->value('AWS_ACCESS_KEY_ID'), $this->value('AWS_SECRET_ACCESS_KEY'), CarbonImmutable::now(), 'ses');

        return $this->http->sendRaw('POST', "https://{$host}{$path}", $body, $headers);
    }

    private function email(SentMessage $message): Email
    {
        $original = $message->getOriginalMessage();

        if (! $original instanceof Message) {
            throw new LogicException('Only composed messages can be sent through a provider API.');
        }

        $email = MessageConverter::toEmail($original);

        if ($email->getAttachments() !== []) {
            throw new LogicException('launchroom sends no attachments; add them to the provider payloads first.');
        }

        return $email;
    }

    /**
     * @param  array<Address>  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_values(array_map(static fn (Address $address): string => $address->toString(), $addresses));
    }

    private function body(mixed $body): string
    {
        return is_resource($body) ? (string) stream_get_contents($body) : (is_string($body) ? $body : '');
    }

    private function value(string $key): string
    {
        return $this->values[$key] ?? '';
    }

    /** The provider's own sentence: `message` at Resend and SES, `Message` at Postmark. */
    private function reason(Response $response): string
    {
        $json = $response->json();
        $reason = is_array($json) ? ($json['message'] ?? $json['Message'] ?? null) : null;

        return is_string($reason) && $reason !== '' ? $reason : "it answered {$response->status()}.";
    }
}
