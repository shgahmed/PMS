<?php

namespace Modules\Rental\Console;

use Illuminate\Console\Command;
use Modules\Rental\Models\Lease;

class ExpireLeasesCommand extends Command
{
    protected $signature = 'rental:expire-leases';

    protected $description = 'Mark active leases whose end date has passed as expired (the unit stays occupied until the lease is terminated or renewed).';

    public function handle(): int
    {
        $count = Lease::where('status', 'active')->whereDate('end_date', '<', now()->toDateString())->update(['status' => 'expired']);

        $this->info("{$count} lease(s) marked expired.");

        return self::SUCCESS;
    }
}
