<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Tests\Support;

use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\ValueObjects\Mailbox;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCapabilities;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use DateTimeImmutable;

final class TestFactory
{
    /** @param array<string, float|int> $applicationWeights */
    public static function profile(
        string $id,
        string $provider,
        ?int $daily = 100,
        ?int $monthly = 1000,
        bool $enabled = true,
        float $weight = 1.0,
        int $reserve = 0,
        bool $nativeIdempotency = false,
        array $applicationWeights = [],
        bool $allowBorrowing = true,
    ): ProviderProfile {
        return new ProviderProfile(
            id: $id,
            provider: $provider,
            credentialId: $id,
            enabled: $enabled,
            capabilities: new ProviderCapabilities(nativeIdempotency: $nativeIdempotency),
            dailyLimit: $daily,
            monthlyLimit: $monthly,
            safetyMarginRatio: 0,
            priorityReserve: $reserve,
            routingWeight: $weight,
            applicationWeights: $applicationWeights,
            allowBorrowing: $allowBorrowing,
        );
    }

    public static function message(
        string $idempotencyKey = 'message-1',
        Priority $priority = Priority::Normal,
        ?DateTimeImmutable $deadline = null,
        int $recipientCount = 1,
    ): ProviderMessage {
        $to = [];
        for ($index = 1; $index <= $recipientCount; $index++) {
            $to[] = new Mailbox(sprintf('recipient-%d@example.com', $index));
        }

        return new ProviderMessage(
            context: new MessageContext(
                applicationId: 'test-app',
                purpose: 'account_notification',
                priority: $priority,
                idempotencyKey: $idempotencyKey,
                deadline: $deadline,
            ),
            from: new Mailbox('sender@example.com', 'Example App'),
            sender: null,
            to: $to,
            cc: [],
            bcc: [],
            replyTo: [],
            subject: 'Test transactional message',
            text: 'Test body',
            html: null,
            headers: [],
            attachments: [],
            messageId: $idempotencyKey.'@example.com',
            rawMime: 'test-message',
        );
    }
}
