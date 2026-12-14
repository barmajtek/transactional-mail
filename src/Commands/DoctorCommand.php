<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use BarmajTek\TransactionalMail\Contracts\CredentialResolver;
use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Contracts\RemoteReadinessProbe;
use Illuminate\Console\Command;
use Throwable;

final class DoctorCommand extends Command
{
    protected $signature = 'transactional-mail:doctor {--remote : Query provider account, sender, and DNS readiness without sending}';

    protected $description = 'Validate smart mail configuration without sending a message';

    public function handle(
        ProviderProfileRepository $profiles,
        CredentialResolver $credentials,
        QuotaLedger $quotas,
        RemoteReadinessProbe $remoteReadiness,
    ): int {
        if (! config('transactional-mail.enabled')) {
            $this->warn('Transactional mail is disabled.');

            return self::SUCCESS;
        }

        $issues = [];
        if (strlen((string) config('transactional-mail.recipient_hash_key')) < 32) {
            $issues[] = 'Recipient hashing key is missing or too short.';
        }
        if (config('transactional-mail.ledger.driver') === 'null') {
            $issues[] = 'A durable delivery ledger is required before production activation.';
        }

        $enabledProfiles = array_values(array_filter(
            $profiles->all(),
            static fn ($profile): bool => $profile->enabled,
        ));
        if ($enabledProfiles === []) {
            $issues[] = 'No provider profile is enabled.';
        }

        foreach ($enabledProfiles as $profile) {
            try {
                $credentials->resolve($profile);
                $quotas->snapshot($profile, (string) config('transactional-mail.application_id'));
                $this->line(sprintf('%s: configured and quota store reachable', $profile->id));

                if ($this->option('remote') && $profile->provider === 'mailjet') {
                    $senderAddress = (string) config('transactional-mail.canary.from_address');
                    $report = $remoteReadiness->check($profile, $senderAddress);
                    $evidence = implode(', ', array_map(
                        static fn (string $key, string|bool|null $value): string => sprintf(
                            '%s=%s',
                            $key,
                            is_bool($value) ? ($value ? 'true' : 'false') : ($value ?? 'unknown'),
                        ),
                        array_keys($report->evidence),
                        array_values($report->evidence),
                    ));
                    $this->line(sprintf(
                        '%s: remote readiness %s (%s; %s; checked_at=%s)',
                        $profile->id,
                        $report->ready ? 'ready' : 'blocked',
                        $report->code,
                        $evidence,
                        $report->checkedAt->format(DATE_ATOM),
                    ));

                    if (! $report->ready) {
                        $issues[] = sprintf('%s: remote readiness failed (%s).', $profile->id, $report->code);
                    }
                }
            } catch (Throwable) {
                $issues[] = sprintf('%s: configuration or quota store check failed.', $profile->id);
            }
        }

        foreach ($issues as $issue) {
            $this->error($issue);
        }

        return $issues === [] ? self::SUCCESS : self::FAILURE;
    }
}
