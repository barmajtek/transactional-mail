<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Commands;

use Illuminate\Console\Command;

final class ReconcileCommand extends Command
{
    protected $signature = 'transactional-mail:reconcile
        {--provider= : Provider profile}
        {--attempt= : Local attempt identifier}';

    protected $description = 'Describe the manual reconciliation path for an ambiguous delivery';

    public function handle(): int
    {
        $this->warn('Automatic ambiguous-outcome reconciliation is not enabled.');
        $this->line('Check the provider event/message history, then apply the signed receipt through the host application.');
        $this->line('Never resend through a different provider until non-acceptance is proven.');

        return self::SUCCESS;
    }
}
