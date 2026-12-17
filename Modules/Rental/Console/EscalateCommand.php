<?php

namespace Modules\Rental\Console;

use Illuminate\Console\Command;
use Modules\Rental\Services\EscalationService;

class EscalateCommand extends Command
{
    protected $signature = 'rental:escalate';

    protected $description = 'Alert managers (and the owner when it drags on) about late tasks, overdue bills and stale complaints.';

    public function handle(EscalationService $service): int
    {
        $n = $service->run();
        $this->info("Alerts: {$n['tasks']} task, {$n['bills']} bill, {$n['complaints']} complaint, {$n['payables']} supplier bill, {$n['budgets']} budget, {$n['documents']} document ({$n['sms']} sms).");

        return self::SUCCESS;
    }
}
