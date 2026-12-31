<?php

namespace Modules\Rental\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Rental\Console\BillAdvancesCommand;
use Modules\Rental\Console\ApplyIncrementsCommand;
use Modules\Rental\Console\EscalateCommand;
use Modules\Rental\Console\ExpireLeasesCommand;
use Modules\Rental\Console\GenerateTasksCommand;
use Modules\Rental\Console\SendRemindersCommand;
use Modules\Core\Events\ChequeBounced;
use Modules\Rental\Events\BillIssued;
use Modules\Rental\Listeners\ReverseReceiptOnChequeBounce;
use Modules\Rental\Events\PaymentReceived;
use Modules\Core\Services\LedgerRegistry;
use Modules\Core\Services\ReportRegistry;
use Modules\Rental\Reports\AgingReport;
use Modules\Rental\Reports\CollectionReport;
use Modules\Rental\Reports\ComplaintReport;
use Modules\Rental\Reports\DepositReport;
use Modules\Rental\Reports\LeaseExpiryReport;
use Modules\Rental\Reports\OccupancyReport;
use Modules\Rental\Reports\TaxReport;
use Modules\Rental\Reports\TenantListReport;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Support\Money;
use Modules\Rental\Ledger\AllocationPoster;
use Modules\Rental\Ledger\BillPoster;
use Modules\Rental\Ledger\DepositPoster;
use Modules\Rental\Ledger\OtherIncomePoster;
use Modules\Rental\Ledger\PaymentPoster;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\PaymentAllocation;
use Modules\Rental\Services\TenantNotifier;

/** Module A - Rental & Property Operations. Registered only when MODULE_RENTAL=true. */
class RentalServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../Routes/portal.php');

        // The tenant hears about their bill and their payment (only when SMS is switched on).
        Event::listen(BillIssued::class, fn (BillIssued $e) => $this->app->make(TenantNotifier::class)->billIssued($e->bill));
        Event::listen(PaymentReceived::class, fn (PaymentReceived $e) => $this->app->make(TenantNotifier::class)->paymentReceived($e->payment));

        Event::listen(ChequeBounced::class, ReverseReceiptOnChequeBounce::class);

        $this->registerLedger();
        $this->registerReports();

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireLeasesCommand::class, GenerateTasksCommand::class, ApplyIncrementsCommand::class, SendRemindersCommand::class, EscalateCommand::class, BillAdvancesCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('rental:expire-leases')->dailyAt('00:10');
            $schedule->command('rental:apply-increments')->dailyAt('00:15');
            $schedule->command('rental:send-reminders')->dailyAt('09:00');
            $schedule->command('rental:escalate')->dailyAt('18:00');
            $schedule->command('tasks:generate')->dailyAt('00:05');
        });
    }

    /** What the report center can show about renting. */
    private function registerReports(): void
    {
        $reports = $this->app->make(ReportRegistry::class);
        foreach ([CollectionReport::class, AgingReport::class, DepositReport::class, OccupancyReport::class, LeaseExpiryReport::class, TenantListReport::class, ComplaintReport::class, TaxReport::class] as $class) {
            $reports->register($this->app->make($class));
        }
    }

    /** Rent, receipts and deposits feed the books; the checks tell whether the books and the tenants' own records still agree. */
    private function registerLedger(): void
    {
        $ledger = $this->app->make(LedgerRegistry::class);
        $ledger->register('bill', Bill::class, BillPoster::class);
        $ledger->register('payment', Payment::class, PaymentPoster::class);
        $ledger->register('allocation', PaymentAllocation::class, AllocationPoster::class);
        $ledger->register('other_income', OtherIncome::class, OtherIncomePoster::class);
        $ledger->register('deposit', DepositTransaction::class, DepositPoster::class);
        // reversing a payment changes what its allocations mean
        $ledger->dependent(Payment::class, 'allocation', fn (Payment $p) => $p->allocations()->get());

        $ledger->addCheck(function () {
            $books = fn (string $key) => $this->app->make(LedgerReportService::class)->balanceOf($key);
            $deposit = DepositTransaction::query()->get(['type', 'amount'])
                ->sum(fn ($d) => ($d->type === 'received' ? 1 : -1) * Money::cents($d->amount));
            // An issued advance bill is already a deposit liability; the held amount is recorded only when it is paid.
            $deposit += Money::cents(Bill::query()->where('bill_kind', Bill::ADVANCE)->whereIn('status', Bill::OPEN)->sum('balance'));

            return [
                ['key' => 'ar', 'label' => 'Rent receivable', 'books' => $books('ar'),
                    'records' => Money::cents(Bill::query()->whereIn('status', Bill::OPEN)->sum('balance'))],
                ['key' => 'advances', 'label' => 'Tenant advances', 'books' => $books('advances'),
                    'records' => Money::cents(Payment::query()->where('status', 'received')->sum('advance_credit'))],
                ['key' => 'deposits', 'label' => 'Security deposits', 'books' => $books('deposits'), 'records' => $deposit],
            ];
        });
    }
}
