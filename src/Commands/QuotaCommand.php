<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use Illuminate\Console\Command;
use Throwable;

final class QuotaCommand extends Command
{
    protected $signature = 'transactional-mail:quota';

    protected $description = 'Show redacted provider quota and circuit state';

    public function handle(ProviderProfileRepository $profiles, QuotaLedger $quotas): int
    {
        $rows = [];
        $failed = false;

        foreach ($profiles->all() as $profile) {
            try {
                $snapshot = $quotas->snapshot(
                    $profile,
                    (string) config('transactional-mail.application_id'),
                );
                $rows[] = [
                    $profile->id,
                    $profile->enabled ? 'yes' : 'no',
                    $this->quota($snapshot->dailyUsed, $snapshot->dailyLimit),
                    $this->quota($snapshot->monthlyUsed, $snapshot->monthlyLimit),
                    $snapshot->isCircuitOpen(now()->toDateTimeImmutable()) ? 'open' : 'closed',
                ];
            } catch (Throwable) {
                $failed = true;
                $rows[] = [$profile->id, $profile->enabled ? 'yes' : 'no', 'unavailable', 'unavailable', 'unknown'];
            }
        }

        $this->table(
            ['Profile', 'Enabled', 'Daily', 'Monthly', 'Circuit'],
            $rows,
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function quota(int $used, ?int $limit): string
    {
        return $limit === null ? sprintf('%d / unlimited', $used) : sprintf('%d / %d', $used, $limit);
    }
}
