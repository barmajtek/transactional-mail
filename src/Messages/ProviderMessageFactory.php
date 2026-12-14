<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Messages;

use BarmajTek\TransactionalMail\Context\MessageContextHeaders;
use BarmajTek\TransactionalMail\Exceptions\InvalidMessageException;
use BarmajTek\TransactionalMail\ValueObjects\Mailbox;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use BarmajTek\TransactionalMail\ValueObjects\ProviderAttachment;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

final readonly class ProviderMessageFactory
{
    /**
     * @var list<string>
     */
    private const STRUCTURAL_HEADERS = [
        'bcc',
        'cc',
        'content-transfer-encoding',
        'content-type',
        'date',
        'from',
        'message-id',
        'mime-version',
        'reply-to',
        'return-path',
        'sender',
        'subject',
        'to',
    ];

    public function __construct(
        private int $maxAttachmentBytes = 10_000_000,
        private int $maxMessageBytes = 20_000_000,
    ) {}

    public function make(Email $email, MessageContext $context): ProviderMessage
    {
        $from = $email->getFrom();

        if (count($from) !== 1) {
            throw new InvalidMessageException('Exactly one From mailbox is required.');
        }

        $rawMime = $email->toString();

        if (strlen($rawMime) > $this->maxMessageBytes) {
            throw new InvalidMessageException('The MIME message exceeds the configured size limit.');
        }

        $messageId = $email->getHeaders()->get('Message-ID')?->getBodyAsString()
            ?? substr($context->idempotencyHash(), 0, 40).'@transactional-mail.invalid';

        return new ProviderMessage(
            context: $context,
            from: $this->mailbox($from[0]),
            sender: ($sender = $email->getSender()) === null ? null : $this->mailbox($sender),
            to: $this->mailboxes(array_values($email->getTo())),
            cc: $this->mailboxes(array_values($email->getCc())),
            bcc: $this->mailboxes(array_values($email->getBcc())),
            replyTo: $this->mailboxes(array_values($email->getReplyTo())),
            subject: $email->getSubject() ?? '',
            text: $this->body($email->getTextBody(), 'text body'),
            html: $this->body($email->getHtmlBody(), 'HTML body'),
            headers: $this->headers($email),
            attachments: $this->attachments(array_values($email->getAttachments())),
            messageId: trim($messageId, " \t\n\r\0\x0B<>"),
            rawMime: $rawMime,
        );
    }

    private function mailbox(Address $address): Mailbox
    {
        return new Mailbox($address->getAddress(), $address->getName());
    }

    /**
     * @param  list<Address>  $addresses
     * @return list<Mailbox>
     */
    private function mailboxes(array $addresses): array
    {
        return array_map(fn (Address $address): Mailbox => $this->mailbox($address), $addresses);
    }

    /**
     * @return array<string, list<string>>
     */
    private function headers(Email $email): array
    {
        $headers = [];
        $internal = array_map('strtolower', MessageContextHeaders::INTERNAL);

        foreach ($email->getHeaders()->all() as $header) {
            $name = $header->getName();
            $normalized = strtolower($name);

            if (in_array($normalized, self::STRUCTURAL_HEADERS, true)
                || in_array($normalized, $internal, true)
                || preg_match('/authorization|api[-_]?key|password|secret|token/i', $name) === 1) {
                continue;
            }

            $headers[$name] ??= [];
            $headers[$name][] = $header->getBodyAsString();
        }

        return $headers;
    }

    /**
     * @param  list<DataPart>  $parts
     * @return list<ProviderAttachment>
     */
    private function attachments(array $parts): array
    {
        $attachments = [];
        $totalBytes = 0;

        foreach ($parts as $part) {
            $content = $this->body($part->getBody(), 'attachment') ?? '';
            $totalBytes += strlen($content);

            if ($totalBytes > $this->maxAttachmentBytes) {
                throw new InvalidMessageException('Attachments exceed the configured size limit.');
            }

            $attachments[] = new ProviderAttachment(
                filename: $part->getFilename() ?? 'attachment',
                contentType: $part->getMediaType().'/'.$part->getMediaSubtype(),
                content: $content,
                disposition: $part->getDisposition() ?? 'attachment',
                contentId: $part->getContentId(),
            );
        }

        return $attachments;
    }

    /**
     * @param  resource|string|null  $body
     */
    private function body(mixed $body, string $label): ?string
    {
        if ($body === null || is_string($body)) {
            return $body;
        }

        if (! is_resource($body)) {
            throw new InvalidMessageException(sprintf('Unsupported %s representation.', $label));
        }

        $position = ftell($body);
        $content = stream_get_contents($body, $this->maxMessageBytes + 1);

        if ($position !== false) {
            fseek($body, $position);
        }

        if ($content === false || strlen($content) > $this->maxMessageBytes) {
            throw new InvalidMessageException(sprintf('Unable to safely read %s.', $label));
        }

        return $content;
    }
}
