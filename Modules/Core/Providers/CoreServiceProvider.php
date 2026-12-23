<?php

namespace Modules\Core\Providers;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Console\GenerateRecurringExpensesCommand;
use Modules\Core\Console\MakeOwnerCommand;
use Modules\Core\Console\RebuildLedgerCommand;
use Modules\Core\Console\SendInvestorStatementsCommand;
use Modules\Core\Ledger\ExpensePoster;
use Modules\Core\Ledger\PettyCashPoster;
use Modules\Core\Models\Expense;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Models\PettyCashTxn;
use Modules\Core\Services\LedgerRegistry;
use Modules\Core\Reports\BudgetActualReport;
use Modules\Core\Reports\BuildingProfitReport;
use Modules\Core\Reports\ChequeReport;
use Modules\Core\Reports\ExpenseReport;
use Modules\Core\Services\ReportRegistry;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Support\Money;
use Modules\Construction\Services\BudgetService as ConsBudgetService;
use Modules\Construction\Services\MaterialService;
use Modules\Core\Events\ApprovalDecided;
use Modules\Core\Events\ApprovalUnapproved;
use Modules\Core\Listeners\AssignOwnerToFirstUser;
use Modules\Core\Services\BudgetService;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\PettyCashService;
use Modules\Core\Services\PurchaseOrderService;
use Modules\Core\Services\Sms\HttpGateway;
use Modules\Core\Services\Sms\LogGateway;
use Modules\Core\Services\Sms\SmsGateway;

class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LedgerRegistry::class);
        $this->app->singleton(ReportRegistry::class);

        $this->app->bind(SmsGateway::class, fn () => config('cpms.sms.driver') === 'http'
            ? new HttpGateway((array) config('cpms.sms.http'))
            : new LogGateway);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        // Owner role bypasses every permission check.
        // For everybody else a user-wise "allow" / "deny" beats what the roles say.
        Gate::before(function ($user, $ability) {
            if (! method_exists($user, 'hasRole')) {
                return null;
            }

            if ($user->hasRole(config('cpms.owner_role', 'owner'))) {
                return true;
            }

            // On a button's own request, that button's permission decides the older permission checks.
            $button = \Modules\Core\Support\ButtonPermissions::forRequest(request());
            // Cancelling an approved expense still needs the approve permission, so that check stays as it is.
            $keepsOwnCheck = $button && $button[0] === 'core.expenses.cancel' && $ability === 'core.expenses.approve';

            $approvalDecision = $button && in_array($button[0], ['core.approvals.approve', 'core.approvals.reject', 'core.approvals.unapprove'], true);

            if ($button && ! $keepsOwnCheck && ! $approvalDecision && $ability !== $button[0] && in_array($ability, $button[1], true)) {
                $allowed = $user->can($button[0]);
                foreach ($button[2] ?? [] as $extra) {
                    $allowed = $allowed && $user->can($extra);
                }

                return $allowed;
            }

            if (\Modules\Core\Support\ButtonPermissions::inheritedFromDirectPermission($user, (string) $ability)) {
                return true;
            }

            $effect = method_exists($user, 'permissionOverrides')
                ? $user->permissionOverrides->firstWhere('permission', $ability)?->effect
                : null;

            return match ($effect) {
                'allow' => true,
                'deny' => false,
                // no personal rule: what the roles say (this replaces the check spatie/laravel-permission
                // registers itself, see config/permission.php, so that the personal rule above comes first)
                default => method_exists($user, 'checkPermissionTo') && $user->checkPermissionTo($ability) ? true : null,
            };
        });

        // Very first registered account becomes the owner (bootstrap convenience).
        Event::listen(Registered::class, AssignOwnerToFirstUser::class);

        Event::listen(Login::class, function (Login $event) {
            if ($event->guard !== 'web') {   // tenants log in through their own guard
                return;
            }
            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
        });

        // A decided approval tells its subject (PO / expense / requisition …) what to do next.
        Event::listen(ApprovalDecided::class, function (ApprovalDecided $e) {
            match ($e->approval->type) {
                'purchase_order', 'purchase_requisition' => $this->app->make(PurchaseOrderService::class)->onDecided($e->approval),
                'expense' => $this->app->make(ExpenseService::class)->onDecided($e->approval),
                'requisition' => $this->app->make(MaterialService::class)->onDecided($e->approval),
                'petty_cash' => $this->app->make(PettyCashService::class)->onDecided($e->approval),
                'core_budget' => $this->app->make(BudgetService::class)->onDecided($e->approval),
                'budget', 'budget_transfer' => $this->app->make(ConsBudgetService::class)->onDecided($e->approval),
                default => null,
            };
        });

        // Final-chain unapprove puts the subject back to waiting.
        Event::listen(ApprovalUnapproved::class, function (ApprovalUnapproved $e) {
            match ($e->approval->type) {
                'purchase_order', 'purchase_requisition' => $this->app->make(PurchaseOrderService::class)->onUnapproved($e->approval),
                'expense' => $this->app->make(ExpenseService::class)->onUnapproved($e->approval),
                'requisition' => $this->app->make(MaterialService::class)->onUnapproved($e->approval),
                'petty_cash' => $this->app->make(PettyCashService::class)->onUnapproved($e->approval),
                'core_budget' => $this->app->make(BudgetService::class)->onUnapproved($e->approval),
                'budget', 'budget_transfer' => $this->app->make(ConsBudgetService::class)->onUnapproved($e->approval),
                default => null,
            };
        });

        // The books follow the records: an approved expense, money given to / taken back from the petty cash box.
        $ledger = $this->app->make(LedgerRegistry::class);
        $ledger->register('expense', Expense::class, ExpensePoster::class);
        $ledger->register('petty', PettyCashTxn::class, PettyCashPoster::class);
        // Payroll / advances post through Expense (Staff & Salary category) — no separate poster.
        // Cheque register tracks bank clearing; rent/expense money is posted when the receipt/expense is saved.
        $ledger->addCheck(fn () => [[
            'key' => 'petty', 'label' => 'Petty cash',
            'books' => $this->app->make(LedgerReportService::class)->balanceOf('petty'),
            'records' => Money::cents(PettyCashAccount::query()->sum('balance')),
        ]]);

        $reports = $this->app->make(ReportRegistry::class);
        foreach ([ExpenseReport::class, BuildingProfitReport::class, BudgetActualReport::class, ChequeReport::class] as $class) {
            $reports->register($this->app->make($class));
        }

        if ($this->app->runningInConsole()) {
            $this->commands([MakeOwnerCommand::class, GenerateRecurringExpensesCommand::class, RebuildLedgerCommand::class, SendInvestorStatementsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('expenses:generate-recurring')->dailyAt('00:20');
            $schedule->command('investors:send-statements')->monthlyOn(2, '08:00');
        });
    }
}
