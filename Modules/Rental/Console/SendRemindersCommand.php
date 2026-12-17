<?php

namespace Modules\Rental\Console;

use Illuminate\Console\Command;
use Modules\Rental\Services\TenantNotifier;

class SendRemindersCommand extends Command
{
    protected $signature = 'rental:send-reminders';

    protected $description = 'Text tenants whose bill is about to fall due or is overdue (needs SMS_ENABLED=true).';

    public function handle(TenantNotifier $notifier): int
    {
        $n = $notifier->sendReminders();
        $this->info("{$n['soon']} due-soon and {$n['overdue']} overdue reminder(s) sent.");

        return self::SUCCESS;
    }
}
