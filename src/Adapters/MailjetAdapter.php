<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Adapters;

use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\ProviderAttachment;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;

final class MailjetAdapter extends AbstractApiAdapter
{
    public function provider(): string
    {
        return 'mailjet';
    }

    protected function request(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
        ProviderCredentials $credentials,
    ): HttpRequest {
        $payload = [
            'From' => $this->namedMany([$message->from])[0],
            'To' => $this->namedMany($message->to),
            'Cc' => $this->namedMany($message->cc),
            'Bcc' => $this->namedMany($message->bcc),
            'ReplyTo' => isset($message->replyTo[0]) ? $this->namedMany([$message->replyTo[0]])[0] : null,
            'Subject' => $message->subject,
            'TextPart' => $message->text,
            'HTMLPart' => $message->html,
            'Headers' => $this->flattenHeaders($message->headers),
            // Receipts and alerts must never carry tracking: Mailjet otherwise rewrites
            // every link to its own domain, adds a hidden link and a 1px image, and
            // Gmail scores that as phishing (spam verdict on 2026-12-06).
            'TrackOpens' => 'disabled',
            'TrackClicks' => 'disabled',
            'Attachments' => array_map(
                static fn (ProviderAttachment $attachment): array => array_filter([
                    'ContentType' => $attachment->contentType,
                    'Filename' => $attachment->filename,
                    'Base64Content' => base64_encode($attachment->content),
                    'ContentID' => $attachment->contentId,
                ], static fn (mixed $value): bool => $value !== null),
                $message->attachments,
            ),
        ];

        return new HttpRequest(
            method: 'POST',
            url: ($profile->endpoint ?? 'https://api.mailjet.com/v3.1').'/send',
            headers: [
                'Authorization' => 'Basic '.base64_encode(
                    $credentials->value('api_key').':'.$credentials->value('secret_key'),
                ),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            json: ['Messages' => [
                array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== []),
            ]],
        );
    }

    /**
     * @return array{SendStatus, string, bool}
     */
    protected function classifyFailure(HttpResponse $response): array
    {
        if ($this->isSenderNotValidated($response)) {
            return [
                SendStatus::ConfigurationFailure,
                'sender_not_validated',
                true,
            ];
        }

        return parent::classifyFailure($response);
    }

    protected function acceptedMessageId(HttpResponse $response): ?string
    {
        $json = $response->json();
        $messages = $json['Messages'] ?? null;

        if (! is_array($messages) || ! isset($messages[0]) || ! is_array($messages[0])) {
            return null;
        }

        $first = $messages[0];
        $recipients = $first['To'] ?? null;

        if (is_array($recipients) && isset($recipients[0]) && is_array($recipients[0])) {
            $messageId = $recipients[0]['MessageUUID'] ?? $recipients[0]['MessageID'] ?? null;

            if (is_string($messageId) || is_int($messageId)) {
                return (string) $messageId;
            }
        }

        $messageId = $first['MessageUUID'] ?? $first['MessageID'] ?? null;

        return is_string($messageId) || is_int($messageId) ? (string) $messageId : null;
    }

    private function isSenderNotValidated(HttpResponse $response): bool
    {
        try {
            $messages = $response->json()['Messages'] ?? [];
            if (! is_array($messages)) {
                return false;
            }

            foreach ($messages as $message) {
                if (! is_array($message)) {
                    continue;
                }

                $errors = $message['Errors'] ?? [];
                if (! is_array($errors)) {
                    continue;
                }

                foreach ($errors as $error) {
                    if (! is_array($error)) {
                        continue;
                    }

                    $code = strtolower((string) ($error['ErrorCode'] ?? ''));
                    $text = strtolower((string) ($error['ErrorMessage'] ?? ''));
                    $related = $error['ErrorRelatedTo'] ?? [];
                    $fromRelated = is_array($related) && in_array('From', $related, true);

                    if (
                        $code === 'sender_not_validated'
                        || $code === 'send-0008'
                        || str_contains($text, 'not an authorized sender')
                        || ($fromRelated && str_contains($text, 'sender') && str_contains($text, 'validat'))
                    ) {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }
}
