<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Adapters;

use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Support\AwsSignatureV4;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use JsonException;

/**
 * Amazon SES v2 `SendEmail` with raw MIME content, signed with AWS Signature
 * Version 4. Raw content keeps attachments, inline images and custom headers
 * exactly as the application built them.
 *
 * SES has no idempotency token for `SendEmail`, so this adapter declares no
 * native idempotency: every uncertain outcome is ambiguous and stops delivery.
 */
final class SesAdapter extends AbstractApiAdapter
{
    public function provider(): string
    {
        return 'ses';
    }

    protected function request(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
        ProviderCredentials $credentials,
    ): HttpRequest {
        $region = $credentials->value('region');
        $payload = [
            'Destination' => array_filter([
                'ToAddresses' => array_map(static fn ($mailbox): string => $mailbox->address, $message->to),
                'CcAddresses' => array_map(static fn ($mailbox): string => $mailbox->address, $message->cc),
                'BccAddresses' => array_map(static fn ($mailbox): string => $mailbox->address, $message->bcc),
            ], static fn (array $addresses): bool => $addresses !== []),
            'Content' => [
                'Raw' => ['Data' => base64_encode($message->rawMime)],
            ],
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $url = ($profile->endpoint ?? sprintf('https://email.%s.amazonaws.com', $region)).'/v2/email/outbound-emails';

        $signer = new AwsSignatureV4(
            accessKeyId: $credentials->value('access_key_id'),
            secretAccessKey: $credentials->value('secret_access_key'),
            region: $region,
            service: 'ses',
            sessionToken: $credentials->has('session_token') ? $credentials->value('session_token') : null,
        );

        return new HttpRequest(
            method: 'POST',
            url: $url,
            headers: $signer->sign('POST', $url, [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ], $body, $this->clock->now()),
            json: [],
            body: $body,
        );
    }

    protected function acceptedMessageId(HttpResponse $response): ?string
    {
        $messageId = $response->json()['MessageId'] ?? null;

        return is_string($messageId) ? $messageId : null;
    }

    /**
     * @return array{SendStatus, string, bool}
     */
    protected function classifyFailure(HttpResponse $response): array
    {
        if ($response->status >= 500) {
            return [SendStatus::Ambiguous, 'provider_outcome_unknown', false];
        }

        $type = $this->errorType($response);
        $text = strtolower($this->errorMessage($response));

        return match (true) {
            $type === 'TooManyRequestsException' && (str_contains($text, 'daily') || str_contains($text, 'quota')) => [
                SendStatus::QuotaExhausted,
                'provider_quota_exhausted',
                true,
            ],
            $type === 'LimitExceededException' => [
                SendStatus::QuotaExhausted,
                'provider_quota_exhausted',
                true,
            ],
            $type === 'TooManyRequestsException', $response->status === 429 => [
                SendStatus::Throttled,
                'provider_throttled',
                true,
            ],
            $type === 'MessageRejected' && $this->isIdentityOrSandboxProblem($text) => [
                SendStatus::ConfigurationFailure,
                'sender_or_recipient_not_verified',
                true,
            ],
            in_array($type, [
                'MailFromDomainNotVerifiedException',
                'AccountSuspendedException',
                'SendingPausedException',
                'NotFoundException',
            ], true) => [
                SendStatus::ConfigurationFailure,
                'provider_account_not_ready',
                true,
            ],
            $type === 'MessageRejected', $type === 'BadRequestException' => [
                SendStatus::PermanentRejection,
                'provider_rejected_request',
                true,
            ],
            default => parent::classifyFailure($response),
        };
    }

    private function isIdentityOrSandboxProblem(string $text): bool
    {
        return str_contains($text, 'not verified')
            || str_contains($text, 'sandbox')
            || str_contains($text, 'not authorized')
            || str_contains($text, 'identity');
    }

    private function errorType(HttpResponse $response): string
    {
        $type = $response->header('x-amzn-errortype');

        if ($type === null) {
            $json = $this->errorJson($response);
            $candidate = $json['__type'] ?? $json['code'] ?? $json['Code'] ?? null;
            $type = is_string($candidate) ? $candidate : '';
        }

        // Forms seen in practice: "Name", "Name:http://...", "namespace#Name".
        $type = explode(':', $type, 2)[0];

        return ltrim((string) strrchr('#'.$type, '#'), '#');
    }

    private function errorMessage(HttpResponse $response): string
    {
        $json = $this->errorJson($response);
        $message = $json['message'] ?? $json['Message'] ?? '';

        return is_string($message) ? $message : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function errorJson(HttpResponse $response): array
    {
        try {
            return $response->json();
        } catch (JsonException) {
            return [];
        }
    }
}
