<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Messages\ProviderMessageFactory;
use BarmajTek\TransactionalMail\Routing\QuotaAwareRoutingPolicy;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Illuminate\Console\Command;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class RouteCommand extends Command
{
    protected $signature = 'transactional-mail:route
        {--purpose=diagnostic : Transactional purpose}
        {--priority=normal : background, low, normal, high, or critical}
        {--recipients=1 : Number of synthetic recipients}';

    protected $description = 'Explain a smart routing decision without sending a message';

    public function handle(
        ProviderMessageFactory $messages,
        QuotaAwareRoutingPolicy $policy,
    ): int {
        $priorityOption = $this->option('priority');
        $purposeOption = $this->option('purpose');
        $priority = is_string($priorityOption) ? Priority::tryFrom($priorityOption) : null;
        $recipientCount = filter_var(
            $this->option('recipients'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 50]],
        );
        if ($priority === null || $recipientCount === false) {
            $this->error('Priority or recipient count is invalid.');

            return self::INVALID;
        }

        $email = (new Email)
            ->from(new Address('sender@example.invalid', 'Diagnostic sender'))
            ->subject('Transactional mail routing diagnostic')
            ->text('This message is never sent.');
        for ($index = 1; $index <= $recipientCount; $index++) {
            $email->addTo(sprintf('recipient-%d@example.invalid', $index));
        }

        $context = new MessageContext(
            applicationId: (string) config('transactional-mail.application_id', 'application'),
            purpose: is_string($purposeOption) ? $purposeOption : 'diagnostic',
            priority: $priority,
            idempotencyKey: 'diagnostic-'.bin2hex(random_bytes(8)),
            deadline: now()->addMinutes(5)->toDateTimeImmutable(),
        );
        $candidates = $policy->candidates($messages->make($email, $context));

        $this->table(
            ['Profile', 'Provider', 'Eligible', 'Score', 'Reasons'],
            array_map(static fn ($candidate): array => [
                $candidate->profile->id,
                $candidate->profile->provider,
                $candidate->eligible ? 'yes' : 'no',
                number_format($candidate->score, 3, '.', ''),
                implode(', ', $candidate->reasons),
            ], $candidates),
        );

        return self::SUCCESS;
    }
}
