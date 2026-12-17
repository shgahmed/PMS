<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Investor;
use Modules\Core\Services\InvestorMailer;

class SendInvestorStatementsCommand extends Command
{
    protected $signature = 'investors:send-statements {--month= : Month to send, as 2027-01 (default: last month)} {--force : Send again even if it was sent}';

    protected $description = 'Mail every investor the statement of last month.';

    public function handle(InvestorMailer $mailer): int
    {
        $month = $this->option('month') ? Carbon::createFromFormat('Y-m', (string) $this->option('month'))->startOfMonth() : now()->subMonthNoOverflow()->startOfMonth();
        $count = [];

        Investor::query()->where('is_active', true)->where('email_statements', true)->orderBy('id')->each(function (Investor $i) use ($mailer, $month, &$count) {
            $r = $mailer->send($i, $month, (bool) $this->option('force'));
            $count[$r] = ($count[$r] ?? 0) + 1;
        });

        $this->info('Statements for '.$month->format('Y-m').': '.(($count[InvestorMailer::SENT] ?? 0).' sent, '.($count[InvestorMailer::ALREADY] ?? 0).' already sent, '.($count[InvestorMailer::NO_EMAIL] ?? 0).' without e-mail, '.($count[InvestorMailer::NOTHING] ?? 0).' without buildings, '.($count[InvestorMailer::FAILED] ?? 0).' failed.'));

        return ($count[InvestorMailer::FAILED] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }
}