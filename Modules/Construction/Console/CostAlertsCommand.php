<?php

namespace Modules\Construction\Console;

use Illuminate\Console\Command;
use Modules\Construction\Services\CostAlertService;

class CostAlertsCommand extends Command
{
    protected $signature = 'construction:cost-alerts';

    protected $description = 'Warn about construction budget lines that are nearly used up or over';

    public function handle(CostAlertService $alerts): int
    {
        $r = $alerts->run();
        $this->info("{$r['projects']} project(s) need attention, {$r['alerts']} alert(s) sent.");

        return self::SUCCESS;
    }
}