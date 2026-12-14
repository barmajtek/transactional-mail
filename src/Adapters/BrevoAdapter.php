<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Adapters;

use BarmajTek\TransactionalMail\Support\IdempotencyKey;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\Mailbox;
use BarmajTek\TransactionalMail\ValueObjects\ProviderAttachment;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;

final class BrevoAdapter extends AbstractApiAdapter
{
    public function provider(): string
    {
        return 'brevo';
    }

    protected function request(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
        ProviderCredentials $credentials,
    ): HttpRequest {
        $headers = $this->flattenHeaders($message->headers);
        $headers['Idempotency-Key'] = IdempotencyKey::uuid(
            $message->context->applicationId,
            $message->context->idempotencyKey,
        );
        $headers['X-BarmajTek-Message-ID'] = $message->messageId;

        $payload = [
            'sender' => $this->address($message->from),
            'to' => $this->addresses($message->to),
            'cc' => $this->addresses($message->cc),
            'bcc' => $this->addresses($message->bcc),
            'replyTo' => isset($message->replyTo[0]) ? $this->address($message->replyTo[0]) : null,
            'subject' => $message->subject,
            'htmlContent' => $message->html,
            'textContent' => $message->text,
            'headers' => $headers,
            'attachment' => array_map(
                static fn (ProviderAttachment $attachment): array => [
                    'name' => $attachment->filename,
                    'content' => base64_encode($attachment->content),
                ],
                $message->attachments,
            ),
        ];

        return new HttpRequest(
            method: 'POST',
            url: ($profile->endpoint ?? 'https://api.brevo.com/v3').'/smtp/email',
            headers: [
                'api-key' => $credentials->value('api_key'),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            json: array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== []),
        );
    }

    protected function acceptedMessageId(HttpResponse $response): ?string
    {
        $json = $response->json();
        $messageId = $json['messageId'] ?? null;

        return is_string($messageId) ? $messageId : null;
    }

    /**
     * @return array{email: string, name?: string}
     */
    private function address(Mailbox $mailbox): array
    {
        return array_filter([
            'email' => $mailbox->address,
            'name' => $mailbox->name === '' ? null : $mailbox->name,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  list<Mailbox>  $mailboxes
     * @return list<array{email: string, name?: string}>
     */
    private function addresses(array $mailboxes): array
    {
        return array_map($this->address(...), $mailboxes);
    }
}
