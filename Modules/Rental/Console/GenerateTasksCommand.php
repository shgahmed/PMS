<?php

namespace Modules\Rental\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\Rental\Services\TaskService;

class GenerateTasksCommand extends Command
{
    protected $signature = 'tasks:generate {--date= : Day to generate (default: today)} {--days=1 : How many days, starting from --date}';

    protected $description = 'Create the daily checklist tasks of every building from the active templates (safe to run again).';

    public function handle(TaskService $tasks): int
    {
        $start = $this->option('date') ? Carbon::parse($this->option('date')) : today();
        $created = 0;

        for ($i = 0; $i < max(1, (int) $this->option('days')); $i++) {
            $created += $tasks->generateForDate($start->copy()->addDays($i));
        }

        $this->info("{$created} task(s) created.");

        return self::SUCCESS;
    }
}
