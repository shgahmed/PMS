<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Services\RecurringExpenseService;

class GenerateRecurringExpensesCommand extends Command
{
    protected $signature = 'expenses:generate-recurring';

    protected $description = 'Create the expenses that fall due today (and any missed ones) from the recurring expense templates.';

    public function handle(RecurringExpenseService $service): int
    {
        $n = $service->generate();
        $this->info("{$n['created']} expense(s) created ({$n['approved']} approved automatically).");

        return self::SUCCESS;
    }
}
