<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Tests\Feature;

use BarmajTek\TransactionalMail\Contracts\ReceiptConsumer;
use BarmajTek\TransactionalMail\Tests\TestCase;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

final class ConsumeReceiptsCommandTest extends TestCase
{
    public function test_it_consumes_reclaimed_and_fresh_raw_entries_once_and_acknowledges_each_stream_id(): void
    {
        $stream = 'transactional-mail:receipts:test-application';
        $group = 'transactional-mail-test-application';
        $consumerName = $this->consumerName();
        $connection = $this->createMock(Connection::class);
        $redis = $this->createMock(Factory::class);
        $consumer = $this->createMock(ReceiptConsumer::class);
        $calls = [];
        $receipts = [];

        $connection->method('command')->willReturnCallback(
            static function (string $command, array $arguments) use (&$calls): mixed {
                $calls[] = [$command, $arguments];

                return match (count($calls)) {
                    1 => true,
                    2 => [
                        '0-0',
                        [
                            [
                                '1755252000000-0',
                                [
                                    'event_id', 'control-event-reclaimed',
                                    'provider', 'resend',
                                    'external_message_id', 'provider-message-reclaimed',
                                    'status', 'delivered',
                                    'occurred_at', '2026-08-15T10:00:00+00:00',
                                ],
                            ],
                        ],
                        [],
                    ],
                    3 => [
                        [
                            'transactional-mail:receipts:test-application',
                            [
                                [
                                    '1755252000000-0',
                                    [
                                        'event_id', 'must-not-reprocess',
                                        'provider', 'resend',
                                        'external_message_id', 'provider-message-duplicate',
                                        'status', 'delivered',
                                    ],
                                ],
                                [
                                    '1755252000001-0',
                                    [
                                        'event_id', 'control-event-fresh',
                                        'provider', 'resend',
                                        'external_message_id', 'provider-message-fresh',
                                        'status', 'bounced',
                                        'occurred_at', '2026-08-15T10:00:01+00:00',
                                    ],
                                ],
                            ],
                        ],
                    ],
                    4, 5 => 1,
                    default => throw new RuntimeException('Unexpected Redis command.'),
                };
            },
        );
        $redis->expects($this->once())
            ->method('connection')
            ->with('transactional_mail')
            ->willReturn($connection);
        $consumer->method('consume')->willReturnCallback(
            static function (NormalizedReceipt $receipt) use (&$receipts): void {
                $receipts[] = $receipt;
            },
        );

        app()->instance(Factory::class, $redis);
        app()->instance(ReceiptConsumer::class, $consumer);

        $exitCode = Artisan::call('transactional-mail:consume-receipts', [
            '--limit' => 3,
            '--block' => 25,
            '--min-idle' => 2_500,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Processed 2 receipts.', $output);
        $this->assertSame([
            ['xgroup', ['CREATE', $stream, $group, '0', 'MKSTREAM']],
            ['xautoclaim', [
                $stream,
                $group,
                $consumerName,
                2_500,
                '0-0',
                'COUNT',
                3,
            ]],
            ['xreadgroup', [
                'GROUP',
                $group,
                $consumerName,
                'COUNT',
                2,
                'BLOCK',
                25,
                'STREAMS',
                $stream,
                '>',
            ]],
            ['xack', [$stream, $group, '1755252000000-0']],
            ['xack', [$stream, $group, '1755252000001-0']],
        ], $calls);
        $this->assertSame(
            ['control-event-reclaimed', 'control-event-fresh'],
            array_map(
                static fn (NormalizedReceipt $receipt): string => $receipt->eventId,
                $receipts,
            ),
        );
    }

    public function test_it_supports_phpredis_shapes_and_keeps_replayed_control_plane_event_ids_stable(): void
    {
        $stream = 'transactional-mail:receipts:test-application';
        $group = 'transactional-mail-test-application';
        $consumerName = $this->consumerName();
        $connection = $this->createMock(PhpRedisConnection::class);
        $redis = $this->createMock(Factory::class);
        $consumer = $this->createMock(ReceiptConsumer::class);
        $calls = [];
        $receipts = [];

        $connection->method('command')->willReturnCallback(
            static function (string $command, array $arguments) use (&$calls): mixed {
                $calls[] = [$command, $arguments];

                return match (count($calls)) {
                    1 => true,
                    2 => [
                        '0-0',
                        [
                            '1755252000100-0' => [
                                'event_id' => 'control-event-replayed',
                                'provider' => 'resend',
                                'external_message_id' => 'provider-message-replayed',
                                'status' => 'delivered',
                                'occurred_at' => '2026-08-15T10:00:00+00:00',
                            ],
                        ],
                        [],
                    ],
                    3 => [
                        'transactional-mail:receipts:test-application' => [
                            '1755252000101-0' => [
                                'event_id' => 'control-event-replayed',
                                'provider' => 'resend',
                                'external_message_id' => 'provider-message-replayed',
                                'status' => 'delivered',
                                'occurred_at' => '2026-08-15T10:00:00+00:00',
                            ],
                        ],
                    ],
                    4, 5 => 1,
                    default => throw new RuntimeException('Unexpected Redis command.'),
                };
            },
        );
        $redis->expects($this->once())
            ->method('connection')
            ->with('transactional_mail')
            ->willReturn($connection);
        $consumer->method('consume')->willReturnCallback(
            static function (NormalizedReceipt $receipt) use (&$receipts): void {
                $receipts[] = $receipt;
            },
        );

        app()->instance(Factory::class, $redis);
        app()->instance(ReceiptConsumer::class, $consumer);

        $exitCode = Artisan::call('transactional-mail:consume-receipts', [
            '--limit' => 4,
            '--block' => 50,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Processed 2 receipts.', $output);
        $this->assertSame([
            ['xgroup', ['CREATE', $stream, $group, '0', true]],
            ['xautoclaim', [
                $stream,
                $group,
                $consumerName,
                60_000,
                '0-0',
                4,
            ]],
            ['xreadgroup', [
                $group,
                $consumerName,
                [$stream => '>'],
                3,
                50,
            ]],
            ['xack', [$stream, $group, ['1755252000100-0']]],
            ['xack', [$stream, $group, ['1755252000101-0']]],
        ], $calls);
        $this->assertSame(
            ['control-event-replayed', 'control-event-replayed'],
            array_map(
                static fn (NormalizedReceipt $receipt): string => $receipt->eventId,
                $receipts,
            ),
        );
    }

    public function test_it_continues_with_fresh_receipts_when_redis_does_not_support_xautoclaim(): void
    {
        $stream = 'transactional-mail:receipts:test-application';
        $group = 'transactional-mail-test-application';
        $consumerName = $this->consumerName();
        $connection = $this->createMock(Connection::class);
        $redis = $this->createMock(Factory::class);
        $consumer = $this->createMock(ReceiptConsumer::class);
        $calls = [];
        $receipts = [];

        $connection->method('command')->willReturnCallback(
            static function (string $command, array $arguments) use (&$calls): mixed {
                $calls[] = [$command, $arguments];

                return match (count($calls)) {
                    1 => true,
                    2 => throw new RuntimeException("ERR unknown command 'XAUTOCLAIM'"),
                    3 => [
                        'transactional-mail:receipts:test-application' => [
                            [
                                '1755252000200-0',
                                [
                                    'provider', 'resend',
                                    'external_message_id', 'provider-message-fallback',
                                    'status', 'delivered',
                                ],
                            ],
                        ],
                    ],
                    4 => 1,
                    default => throw new RuntimeException('Unexpected Redis command.'),
                };
            },
        );
        $redis->expects($this->once())
            ->method('connection')
            ->with('transactional_mail')
            ->willReturn($connection);
        $consumer->method('consume')->willReturnCallback(
            static function (NormalizedReceipt $receipt) use (&$receipts): void {
                $receipts[] = $receipt;
            },
        );

        app()->instance(Factory::class, $redis);
        app()->instance(ReceiptConsumer::class, $consumer);

        $exitCode = Artisan::call('transactional-mail:consume-receipts', [
            '--limit' => 2,
            '--block' => 10,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString(
            'Redis does not support automatic pending receipt recovery.',
            $output,
        );
        $this->assertStringContainsString('Processed 1 receipts.', $output);
        $this->assertSame([
            ['xgroup', ['CREATE', $stream, $group, '0', 'MKSTREAM']],
            ['xautoclaim', [
                $stream,
                $group,
                $consumerName,
                60_000,
                '0-0',
                'COUNT',
                2,
            ]],
            ['xreadgroup', [
                'GROUP',
                $group,
                $consumerName,
                'COUNT',
                2,
                'BLOCK',
                10,
                'STREAMS',
                $stream,
                '>',
            ]],
            ['xack', [$stream, $group, '1755252000200-0']],
        ], $calls);
        $this->assertCount(1, $receipts);
        $this->assertSame('1755252000200-0', $receipts[0]->eventId);
    }

    private function consumerName(): string
    {
        return substr(hash('sha256', gethostname() ?: 'worker'), 0, 16);
    }
}
