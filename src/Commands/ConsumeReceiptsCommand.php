<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use BarmajTek\TransactionalMail\Contracts\ReceiptConsumer;
use BarmajTek\TransactionalMail\Enums\ReceiptStatus;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Throwable;

final class ConsumeReceiptsCommand extends Command
{
    private const MIN_CLAIM_IDLE_MILLISECONDS = 1_000;

    private const MAX_CLAIM_IDLE_MILLISECONDS = 86_400_000;

    private const MAX_BATCH_SIZE = 1_000;

    protected $signature = 'transactional-mail:consume-receipts
        {--limit=100 : Maximum receipts in this batch}
        {--block=1000 : Redis block time in milliseconds}
        {--min-idle=60000 : Minimum pending idle time before reclaim in milliseconds}';

    protected $description = 'Consume one batch of normalized control-plane delivery receipts';

    public function handle(Factory $redis, ReceiptConsumer $consumer): int
    {
        if (! config('transactional-mail.enabled')) {
            $this->warn('Transactional mail is disabled.');

            return self::SUCCESS;
        }

        $applicationId = (string) config('transactional-mail.application_id');
        $prefix = rtrim((string) config('transactional-mail.redis.namespace'), ':');
        $stream = sprintf('%s:receipts:%s', $prefix, $applicationId);
        $group = 'transactional-mail-'.$applicationId;
        $consumerName = substr(hash('sha256', gethostname() ?: 'worker'), 0, 16);
        $connection = $redis->connection(
            (string) config('transactional-mail.redis.connection'),
        );

        try {
            $connection->command(
                'xgroup',
                $connection instanceof PhpRedisConnection
                    ? ['CREATE', $stream, $group, '0', true]
                    : ['CREATE', $stream, $group, '0', 'MKSTREAM'],
            );
        } catch (Throwable $exception) {
            if (! str_contains($exception->getMessage(), 'BUSYGROUP')) {
                $this->error('Unable to create the receipt consumer group.');

                return self::FAILURE;
            }
        }

        $limit = max(1, min(self::MAX_BATCH_SIZE, (int) $this->option('limit')));
        $block = max(0, min(5000, (int) $this->option('block')));
        $minIdle = max(
            self::MIN_CLAIM_IDLE_MILLISECONDS,
            min(self::MAX_CLAIM_IDLE_MILLISECONDS, (int) $this->option('min-idle')),
        );

        try {
            $response = $connection instanceof PhpRedisConnection
                ? $connection->command('xautoclaim', [
                    $stream,
                    $group,
                    $consumerName,
                    $minIdle,
                    '0-0',
                    $limit,
                ])
                : $connection->command('xautoclaim', [
                    $stream,
                    $group,
                    $consumerName,
                    $minIdle,
                    '0-0',
                    'COUNT',
                    $limit,
                ]);
            $messages = array_slice($this->claimedMessages($response), 0, $limit, true);
        } catch (Throwable $exception) {
            if (! $this->autoClaimUnsupported($exception)) {
                $this->error('Unable to reclaim pending receipts.');

                return self::FAILURE;
            }

            $this->warn('Redis does not support automatic pending receipt recovery.');
            $messages = [];
        }

        $remaining = $limit - count($messages);
        if ($remaining > 0) {
            try {
                $response = $connection instanceof PhpRedisConnection
                    ? $connection->command('xreadgroup', [
                        $group,
                        $consumerName,
                        [$stream => '>'],
                        $remaining,
                        $block,
                    ])
                    : $connection->command('xreadgroup', [
                        'GROUP',
                        $group,
                        $consumerName,
                        'COUNT',
                        $remaining,
                        'BLOCK',
                        $block,
                        'STREAMS',
                        $stream,
                        '>',
                    ]);
            } catch (Throwable) {
                $this->error('Unable to read the receipt stream.');

                return self::FAILURE;
            }

            foreach ($this->messages($response, $stream) as $streamId => $fields) {
                if (count($messages) >= $limit) {
                    break;
                }

                if (! array_key_exists($streamId, $messages)) {
                    $messages[$streamId] = $fields;
                }
            }
        }

        $processed = 0;
        foreach ($messages as $streamId => $fields) {
            try {
                $consumer->consume($this->receipt($streamId, $fields));
                $connection->command(
                    'xack',
                    $connection instanceof PhpRedisConnection
                        ? [$stream, $group, [$streamId]]
                        : [$stream, $group, $streamId],
                );
                $processed++;
            } catch (Throwable) {
                $this->error(sprintf('Receipt %s was not acknowledged.', $streamId));
            }
        }

        $this->info(sprintf('Processed %d receipts.', $processed));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function receipt(string $streamId, array $fields): NormalizedReceipt
    {
        $eventId = $fields['event_id'] ?? '';
        $provider = $fields['provider'] ?? '';
        $providerMessageId = $fields['external_message_id'] ?? '';
        $occurredAt = $fields['occurred_at'] ?? '';

        return new NormalizedReceipt(
            eventId: $eventId === '' ? $streamId : $eventId,
            provider: $provider,
            profileId: $provider,
            status: $this->status($fields['status'] ?? ''),
            providerMessageId: $providerMessageId,
            recipientHash: null,
            occurredAt: $occurredAt === ''
                ? new DateTimeImmutable
                : new DateTimeImmutable($occurredAt),
            metadata: [
                'delivery_id' => $fields['delivery_id'] ?? null,
                'event_type' => $fields['event_type'] ?? null,
            ],
        );
    }

    private function status(string $status): ReceiptStatus
    {
        return match ($status) {
            'delivered' => ReceiptStatus::Delivered,
            'delayed', 'deferred' => ReceiptStatus::Deferred,
            'bounced' => ReceiptStatus::Bounced,
            'complained' => ReceiptStatus::Complained,
            'opened' => ReceiptStatus::Opened,
            'clicked' => ReceiptStatus::Clicked,
            'unsubscribed' => ReceiptStatus::Unsubscribed,
            default => ReceiptStatus::Unknown,
        };
    }

    private function autoClaimUnsupported(Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());
        if (! str_contains($message, 'xautoclaim')) {
            return false;
        }

        foreach (['unknown command', 'unsupported', 'not supported', 'undefined method', 'not a registered'] as $reason) {
            if (str_contains($message, $reason)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function claimedMessages(mixed $response): array
    {
        if (! is_array($response)) {
            return [];
        }

        $messages = $response[1] ?? $response['messages'] ?? null;

        return is_array($messages) ? $this->normalizeMessages($messages) : [];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function messages(mixed $response, string $stream): array
    {
        if (! is_array($response)) {
            return [];
        }

        $messages = $response[$stream] ?? null;
        if (! is_array($messages) && isset($response[0][1]) && is_array($response[0][1])) {
            $messages = $response[0][1];
        }
        if (! is_array($messages)) {
            return [];
        }

        return $this->normalizeMessages($messages);
    }

    /**
     * @param  array<array-key, mixed>  $messages
     * @return array<string, array<string, string>>
     */
    private function normalizeMessages(array $messages): array
    {
        $normalized = [];
        foreach ($messages as $id => $fields) {
            if (is_string($id) && is_array($fields)) {
                $normalized[$id] = $this->fields($fields);

                continue;
            }
            if (
                is_array($fields)
                && isset($fields[0], $fields[1])
                && is_string($fields[0])
                && is_array($fields[1])
            ) {
                $normalized[$fields[0]] = $this->fields($fields[1]);
            }
        }

        return $normalized;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<string, string>
     */
    private function fields(array $fields): array
    {
        if (! array_is_list($fields)) {
            return array_filter($fields, 'is_string');
        }

        $normalized = [];
        for ($index = 0; $index + 1 < count($fields); $index += 2) {
            if (is_string($fields[$index]) && is_string($fields[$index + 1])) {
                $normalized[$fields[$index]] = $fields[$index + 1];
            }
        }

        return $normalized;
    }
}
