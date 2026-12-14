<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Adapters;

use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\ProviderAttachment;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\ProviderQuotaSignal;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;

final class ResendAdapter extends AbstractApiAdapter
{
    public function provider(): string
    {
        return 'resend';
    }

    protected function request(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
        ProviderCredentials $credentials,
    ): HttpRequest {
        $payload = [
            'from' => $this->formatted($message->from),
            'to' => $this->formattedMany($message->to),
            'cc' => $this->formattedMany($message->cc),
            'bcc' => $this->formattedMany($message->bcc),
            'reply_to' => $this->formattedMany($message->replyTo),
            'subject' => $message->subject,
            'html' => $message->html,
            'text' => $message->text,
            'headers' => $this->flattenHeaders($message->headers),
            'attachments' => array_map(
                static fn (ProviderAttachment $attachment): array => [
                    'filename' => $attachment->filename,
                    'content' => base64_encode($attachment->content),
                    'content_type' => $attachment->contentType,
                    'content_id' => $attachment->contentId,
                ],
                $message->attachments,
            ),
        ];

        return new HttpRequest(
            method: 'POST',
            url: ($profile->endpoint ?? 'https://api.resend.com').'/emails',
            headers: [
                'Authorization' => 'Bearer '.$credentials->value('api_key'),
                'Idempotency-Key' => $message->context->idempotencyHash(),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            json: array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== []),
        );
    }

    protected function acceptedMessageId(HttpResponse $response): ?string
    {
        $json = $response->json();
        $messageId = $json['id'] ?? null;

        return is_string($messageId) ? $messageId : null;
    }

    protected function quota(
        HttpResponse $response,
        ProviderProfile $profile,
    ): ProviderQuotaSignal {
        $generic = parent::quota($response, $profile);
        $dailyUsed = $this->integerHeader($response, ['x-resend-daily-quota']);
        $monthlyUsed = $this->integerHeader($response, ['x-resend-monthly-quota']);

        return new ProviderQuotaSignal(
            dailyRemaining: $dailyUsed === null || $profile->dailyLimit === null
                ? $generic->dailyRemaining
                : max(0, $profile->dailyLimit - $dailyUsed),
            monthlyRemaining: $monthlyUsed === null || $profile->monthlyLimit === null
                ? $generic->monthlyRemaining
                : max(0, $profile->monthlyLimit - $monthlyUsed),
            genericRemaining: $generic->genericRemaining,
            resetAt: $generic->resetAt,
            retryAfterSeconds: $generic->retryAfterSeconds,
        );
    }
}
