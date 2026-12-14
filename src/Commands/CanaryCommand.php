<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use BarmajTek\TransactionalMail\Context\MessageContextRegistry;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Exceptions\SmartTransportException;
use BarmajTek\TransactionalMail\Transport\SmartTransport;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Illuminate\Console\Command;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class CanaryCommand extends Command
{
    protected $signature = 'transactional-mail:canary
        {--to= : Allowlisted recipient}
        {--confirm= : Must be exactly SEND}';

    protected $description = 'Send one explicitly confirmed transactional-mail canary';

    public function handle(
        SmartTransport $transport,
        MessageContextRegistry $contexts,
    ): int {
        $recipientOption = $this->option('to');
        $recipient = is_string($recipientOption) ? strtolower(trim($recipientOption)) : '';
        $allowlist = array_map(
            static fn (string $address): string => strtolower(trim($address)),
            (array) config('transactional-mail.canary.allowlist', []),
        );

        if ($this->option('confirm') !== 'SEND' || ! in_array($recipient, $allowlist, true)) {
            $this->error('Canary requires --confirm=SEND and an allowlisted recipient.');

            return self::INVALID;
        }

        $from = (string) config('transactional-mail.canary.from_address');
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Canary sender is not configured.');

            return self::FAILURE;
        }

        $email = (new Email)
            ->from(new Address($from, (string) config('transactional-mail.canary.from_name')))
            ->to($recipient)
            ->subject('Transactional mail canary')
            ->text('This is an explicitly requested transactional mail delivery canary.');
        $contexts->attach($email, new MessageContext(
            applicationId: (string) config('transactional-mail.application_id'),
            purpose: 'delivery_canary',
            priority: Priority::Normal,
            idempotencyKey: 'canary-'.bin2hex(random_bytes(16)),
            deadline: now()->addMinutes(5)->toDateTimeImmutable(),
        ));

        try {
            $sent = $transport->send($email);
        } catch (SmartTransportException $exception) {
            $this->error(sprintf(
                'Canary was not accepted: %s (%s).',
                $exception->status->value,
                $exception->errorCode ?? 'no_code',
            ));

            return self::FAILURE;
        }

        $this->info(sprintf('Canary accepted with provider message ID %s.', $sent?->getMessageId() ?? 'unknown'));

        return self::SUCCESS;
    }
}
