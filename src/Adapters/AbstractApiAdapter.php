<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Adapters;

use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\CredentialResolver;
use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Contracts\ProviderAdapter;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\Mailbox;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\ProviderQuotaSignal;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use DateTimeImmutable;
use Throwable;

abstract class AbstractApiAdapter implements ProviderAdapter
{
    public function __construct(
        protected readonly HttpClient $http,
        protected readonly CredentialResolver $credentials,
        protected readonly Clock $clock,
    ) {}

    final public function send(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
    ): SendOutcome {
        try {
            $credentials = $this->credentials->resolve($profile);
            $request = $this->request($profile, $message, $attempt, $credentials);
        } catch (ConfigurationException) {
            return SendOutcome::rejected(
                SendStatus::ConfigurationFailure,
                'credentials_not_configured',
                true,
                occurredAt: $this->clock->now(),
            );
        }

        try {
            $response = $this->http->send($request);
        } catch (Throwable) {
            return SendOutcome::rejected(
                SendStatus::Ambiguous,
                'network_outcome_unknown',
                false,
                occurredAt: $this->clock->now(),
            );
        }

        $quota = $this->quota($response, $profile);

        if ($response->successful()) {
            try {
                $messageId = $this->acceptedMessageId($response);

                if ($messageId === null || trim($messageId) === '') {
                    return SendOutcome::rejected(
                        SendStatus::Ambiguous,
                        'accepted_response_missing_message_id',
                        false,
                        $quota,
                        $this->clock->now(),
                    );
                }

                return SendOutcome::accepted($messageId, $quota, $this->clock->now());
            } catch (Throwable) {
                return SendOutcome::rejected(
                    SendStatus::Ambiguous,
                    'accepted_response_invalid',
                    false,
                    $quota,
                    $this->clock->now(),
                );
            }
        }

        [$status, $code, $preAcceptance] = $this->classifyFailure($response);

        return SendOutcome::rejected(
            $status,
            $code,
            $preAcceptance,
            $quota,
            $this->clock->now(),
        );
    }

    abstract protected function request(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
        ProviderCredentials $credentials,
    ): HttpRequest;

    abstract protected function acceptedMessageId(HttpResponse $response): ?string;

    /**
     * @return array{SendStatus, string, bool}
     */
    protected function classifyFailure(HttpResponse $response): array
    {
        return match (true) {
            in_array($response->status, [401, 403], true) => [
                SendStatus::ConfigurationFailure,
                'provider_authentication_failed',
                true,
            ],
            $response->status === 402 => [
                SendStatus::QuotaExhausted,
                'provider_quota_exhausted',
                true,
            ],
            $response->status === 429 => [
                SendStatus::Throttled,
                'provider_throttled',
                true,
            ],
            $response->status >= 400 && $response->status < 500 => [
                SendStatus::PermanentRejection,
                'provider_rejected_request',
                true,
            ],
            default => [
                SendStatus::Ambiguous,
                'provider_outcome_unknown',
                false,
            ],
        };
    }

    protected function quota(
        HttpResponse $response,
        ProviderProfile $profile,
    ): ProviderQuotaSignal {
        return new ProviderQuotaSignal(
            dailyRemaining: $this->integerHeader($response, [
                'x-daily-quota-remaining',
                'x-ratelimit-remaining-day',
            ]),
            monthlyRemaining: $this->integerHeader($response, [
                'x-monthly-quota-remaining',
                'x-ratelimit-remaining-month',
            ]),
            genericRemaining: $this->integerHeader($response, [
                'x-ratelimit-remaining',
                'ratelimit-remaining',
                'x-sib-ratelimit-remaining',
            ]),
            resetAt: $this->resetHeader($response),
            retryAfterSeconds: $this->integerHeader($response, ['retry-after']),
        );
    }

    /**
     * @param  list<string>  $names
     */
    protected function integerHeader(HttpResponse $response, array $names): ?int
    {
        foreach ($names as $name) {
            $value = $response->header($name);

            if ($value !== null && preg_match('/\A\s*(\d+)/', $value, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    protected function resetHeader(HttpResponse $response): ?DateTimeImmutable
    {
        $value = $response->header('x-ratelimit-reset') ?? $response->header('ratelimit-reset');

        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            if (ctype_digit(trim($value))) {
                $number = (int) trim($value);

                return $number > 1_000_000_000
                    ? (new DateTimeImmutable)->setTimestamp($number)
                    : $this->clock->now()->modify(sprintf('+%d seconds', $number));
            }

            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    protected function formatted(Mailbox $mailbox): string
    {
        return $mailbox->formatted();
    }

    /**
     * @param  list<Mailbox>  $mailboxes
     * @return list<string>
     */
    protected function formattedMany(array $mailboxes): array
    {
        return array_map($this->formatted(...), $mailboxes);
    }

    /**
     * @param  list<Mailbox>  $mailboxes
     * @return list<array{Email: string, Name?: string}>
     */
    protected function namedMany(array $mailboxes): array
    {
        return array_map(
            static fn (Mailbox $mailbox): array => array_filter([
                'Email' => $mailbox->address,
                'Name' => $mailbox->name === '' ? null : $mailbox->name,
            ], static fn (mixed $value): bool => $value !== null),
            $mailboxes,
        );
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return array<string, string>
     */
    protected function flattenHeaders(array $headers): array
    {
        return array_map(
            static fn (array $values): string => implode(', ', $values),
            $headers,
        );
    }
}
