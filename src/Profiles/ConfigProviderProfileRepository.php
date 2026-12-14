<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Profiles;

use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCapabilities;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use Illuminate\Contracts\Config\Repository;

final readonly class ConfigProviderProfileRepository implements ProviderProfileRepository
{
    public function __construct(
        private Repository $config,
    ) {}

    public function all(): array
    {
        $profiles = $this->config->get('transactional-mail.profiles', []);

        if (! is_array($profiles)) {
            throw new ConfigurationException('transactional-mail.profiles must be an array.');
        }

        $resolved = [];

        foreach ($profiles as $id => $profile) {
            if (! is_string($id) || ! is_array($profile)) {
                throw new ConfigurationException('Each provider profile needs a string ID and array configuration.');
            }

            $resolved[] = $this->make($id, $profile);
        }

        usort(
            $resolved,
            static fn (ProviderProfile $left, ProviderProfile $right): int => $left->id <=> $right->id,
        );

        return $resolved;
    }

    public function find(string $profileId): ?ProviderProfile
    {
        foreach ($this->all() as $profile) {
            if ($profile->id === $profileId) {
                return $profile;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function make(string $id, array $profile): ProviderProfile
    {
        $capabilities = is_array($profile['capabilities'] ?? null) ? $profile['capabilities'] : [];
        $quota = is_array($profile['quota'] ?? null) ? $profile['quota'] : [];
        $circuit = is_array($profile['circuit'] ?? null) ? $profile['circuit'] : [];
        $weights = is_array($profile['application_weights'] ?? null) ? $profile['application_weights'] : [];

        return new ProviderProfile(
            id: $id,
            provider: $this->string($profile, 'driver'),
            credentialId: $this->string($profile, 'credentials', $id),
            enabled: (bool) ($profile['enabled'] ?? false),
            capabilities: new ProviderCapabilities(
                html: (bool) ($capabilities['html'] ?? true),
                text: (bool) ($capabilities['text'] ?? true),
                replyTo: (bool) ($capabilities['reply_to'] ?? true),
                customHeaders: (bool) ($capabilities['custom_headers'] ?? true),
                attachments: (bool) ($capabilities['attachments'] ?? true),
                nativeIdempotency: (bool) ($capabilities['native_idempotency'] ?? false),
                maxRecipients: (int) ($capabilities['max_recipients'] ?? 50),
                maxAttachmentBytes: (int) ($capabilities['max_attachment_bytes'] ?? 10_000_000),
                maxMessageBytes: (int) ($capabilities['max_message_bytes'] ?? 20_000_000),
            ),
            dailyLimit: $this->nullableInt($quota['daily'] ?? null),
            monthlyLimit: $this->nullableInt($quota['monthly'] ?? null),
            safetyMarginRatio: (float) ($quota['safety_margin_ratio'] ?? 0.05),
            safetyMarginMinimum: (int) ($quota['safety_margin_minimum'] ?? 0),
            priorityReserve: (int) ($quota['priority_reserve'] ?? 0),
            routingWeight: (float) ($profile['routing_weight'] ?? 1.0),
            applicationWeights: $weights,
            allowBorrowing: (bool) ($quota['allow_borrowing'] ?? true),
            resetTimezone: (string) ($quota['reset_timezone'] ?? 'UTC'),
            circuitFailureThreshold: (int) ($circuit['failure_threshold'] ?? 3),
            circuitCooldownSeconds: (int) ($circuit['cooldown_seconds'] ?? 300),
            endpoint: isset($profile['endpoint']) && is_string($profile['endpoint'])
                ? rtrim($profile['endpoint'], '/')
                : null,
        );
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function string(array $values, string $key, ?string $default = null): string
    {
        $value = $values[$key] ?? $default;

        if (! is_string($value) || trim($value) === '') {
            throw new ConfigurationException(sprintf('Profile field "%s" must be a non-empty string.', $key));
        }

        return $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
