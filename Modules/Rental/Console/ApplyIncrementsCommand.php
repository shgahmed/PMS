<?php

namespace Modules\Rental\Console;

use Illuminate\Console\Command;
use Modules\Rental\Services\LeaseService;

class ApplyIncrementsCommand extends Command
{
    protected $signature = 'rental:apply-increments';

    protected $description = 'Apply the yearly rent increment of every lease whose date has come, and put future-dated rent changes into force.';

    public function handle(LeaseService $leases): int
    {
        $this->info($leases->applyIncrements().' increment(s) applied.');

        return self::SUCCESS;
    }
}
