<?php

namespace Modules\Rental\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Rental\Services\AdvanceBillService;

class BillAdvancesCommand extends Command
{
    protected $signature = 'rental:bill-advances';

    protected $description = 'Create the missing advance bill for each new-tenant lease that has an advance amount and no advance bill yet.';

    public function handle(AdvanceBillService $advances): int
    {
        $user = User::query()->orderBy('id')->first();
        if (! $user) {
            $this->error('No user is available to issue the advance bills.');

            return self::FAILURE;
        }

        $created = $advances->backfill($user);
        $this->info("{$created} advance bill(s) created.");

        return self::SUCCESS;
    }
}
