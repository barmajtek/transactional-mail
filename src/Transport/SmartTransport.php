<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Transport;

use BarmajTek\TransactionalMail\Contracts\MessageContextResolver;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Exceptions\SmartTransportException;
use BarmajTek\TransactionalMail\Messages\ProviderMessageFactory;
use BarmajTek\TransactionalMail\Routing\SmartRouter;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

final class SmartTransport extends AbstractTransport
{
    public function __construct(
        private readonly MessageContextResolver $contexts,
        private readonly ProviderMessageFactory $messages,
        private readonly SmartRouter $router,
        private readonly bool $strict = true,
        private readonly string $defaultApplicationId = 'application',
        private readonly string $defaultPurpose = 'transactional',
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'smart';
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Email) {
            throw new SmartTransportException(
                SendStatus::PermanentRejection,
                'unsupported_message_type',
            );
        }

        $context = $this->contexts->resolve($original);
        if ($context === null && $this->strict) {
            throw new SmartTransportException(
                SendStatus::ConfigurationFailure,
                'message_context_required',
            );
        }

        $context ??= new MessageContext(
            applicationId: $this->defaultApplicationId,
            purpose: $this->defaultPurpose,
            priority: Priority::Normal,
            idempotencyKey: $message->getMessageId(),
        );

        $outcome = $this->router->send($this->messages->make($original, $context));
        if ($outcome->status !== SendStatus::Accepted || $outcome->providerMessageId === null) {
            throw new SmartTransportException($outcome->status, $outcome->errorCode);
        }

        $message->setMessageId($outcome->providerMessageId);
    }
}
