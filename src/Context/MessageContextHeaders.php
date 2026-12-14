<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Context;

use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use DateTimeImmutable;
use Symfony\Component\Mime\Email;

final class MessageContextHeaders
{
    public const APPLICATION = 'X-BarmajTek-Mail-Application';

    public const PURPOSE = 'X-BarmajTek-Mail-Purpose';

    public const PRIORITY = 'X-BarmajTek-Mail-Priority';

    public const IDEMPOTENCY = 'X-BarmajTek-Mail-Idempotency';

    public const DEADLINE = 'X-BarmajTek-Mail-Deadline';

    /**
     * @var list<string>
     */
    public const INTERNAL = [
        self::APPLICATION,
        self::PURPOSE,
        self::PRIORITY,
        self::IDEMPOTENCY,
        self::DEADLINE,
    ];

    public static function apply(
        Email $email,
        MessageContext $context,
        string $messageIdDomain = 'transactional-mail.invalid',
    ): void {
        $headers = $email->getHeaders();

        foreach (self::INTERNAL as $header) {
            $headers->remove($header);
        }

        $headers->addTextHeader(self::APPLICATION, $context->applicationId);
        $headers->addTextHeader(self::PURPOSE, $context->purpose);
        $headers->addTextHeader(self::PRIORITY, $context->priority->value);
        $headers->addTextHeader(self::IDEMPOTENCY, $context->idempotencyKey);

        if ($context->deadline !== null) {
            $headers->addTextHeader(self::DEADLINE, $context->deadline->format(DATE_ATOM));
        }

        if (! $headers->has('Message-ID')) {
            $domain = preg_replace('/[^a-z0-9.-]/i', '-', $messageIdDomain) ?: 'transactional-mail.invalid';
            $headers->addIdHeader(
                'Message-ID',
                substr($context->idempotencyHash(), 0, 40).'@'.$domain,
            );
        }
    }

    public static function resolve(Email $email): ?MessageContext
    {
        $headers = $email->getHeaders();
        $application = $headers->get(self::APPLICATION)?->getBodyAsString();
        $purpose = $headers->get(self::PURPOSE)?->getBodyAsString();
        $priority = $headers->get(self::PRIORITY)?->getBodyAsString();
        $idempotency = $headers->get(self::IDEMPOTENCY)?->getBodyAsString();

        if ($application === null || $purpose === null || $priority === null || $idempotency === null) {
            return null;
        }

        $deadlineValue = $headers->get(self::DEADLINE)?->getBodyAsString();
        $deadline = $deadlineValue === null || trim($deadlineValue) === ''
            ? null
            : new DateTimeImmutable($deadlineValue);

        return new MessageContext(
            applicationId: trim($application),
            purpose: trim($purpose),
            priority: Priority::from(trim($priority)),
            idempotencyKey: trim($idempotency),
            deadline: $deadline,
        );
    }
}
