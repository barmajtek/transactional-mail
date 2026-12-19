<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use Illuminate\Console\Command;
use Throwable;

final class QuotaCommand extends Command
{
    protected $signature = 'transactional-mail:quota {--json : Print machine-readable JSON for monitoring}';

    protected $description = 'Show redacted provider quota and circuit state';

    public function handle(ProviderProfileRepository $profiles, QuotaLedger $quotas): int
    {
        $rows = [];
        $profilesJson = [];
        $failed = false;

        foreach ($profiles->all() as $profile) {
            try {
                $snapshot = $quotas->snapshot(
                    $profile,
                    (string) config('transactional-mail.application_id'),
                );
                $circuitOpen = $snapshot->isCircuitOpen(now()->toDateTimeImmutable());
                $rows[] = [
                    $profile->id,
                    $profile->enabled ? 'yes' : 'no',
                    $this->quota($snapshot->dailyUsed, $snapshot->dailyLimit),
                    $this->quota($snapshot->monthlyUsed, $snapshot->monthlyLimit),
                    $circuitOpen ? 'open' : 'closed',
                ];
                $profilesJson[] = [
                    'id' => $profile->id,
                    'enabled' => $profile->enabled,
                    'status' => 'ok',
                    'daily' => [
                        'used' => $snapshot->dailyUsed,
                        'limit' => $snapshot->dailyLimit,
                        'remaining' => $snapshot->dailyRemaining(),
                        'resets_at' => $snapshot->dailyResetsAt->format(DATE_ATOM),
                    ],
                    'monthly' => [
                        'used' => $snapshot->monthlyUsed,
                        'limit' => $snapshot->monthlyLimit,
                        'remaining' => $snapshot->monthlyRemaining(),
                        'resets_at' => $snapshot->monthlyResetsAt->format(DATE_ATOM),
                    ],
                    'circuit' => [
                        'state' => $circuitOpen ? 'open' : 'closed',
                        'failures' => $snapshot->circuitFailures,
                        'open_until' => $snapshot->circuitOpenUntil?->format(DATE_ATOM),
                    ],
                ];
            } catch (Throwable) {
                $failed = true;
                $profilesJson[] = [
                    'id' => $profile->id,
                    'enabled' => $profile->enabled,
                    'status' => 'unavailable',
                    'daily' => null,
                    'monthly' => null,
                    'circuit' => null,
                ];
                $rows[] = [$profile->id, $profile->enabled ? 'yes' : 'no', 'unavailable', 'unavailable', 'unknown'];
            }
        }

        if ($this->option('json') === true) {
            $this->line(json_encode(['profiles' => $profilesJson], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $failed ? self::FAILURE : self::SUCCESS;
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
