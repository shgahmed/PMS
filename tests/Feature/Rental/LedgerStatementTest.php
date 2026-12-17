<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Services\LedgerService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class LedgerStatementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $b1;

    private Building $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function bill(Building $b, string $unitNo, string $month): Bill
    {
        $floor = Floor::create(['building_id' => $b->id, 'level_no' => 1, 'name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => $unitNo, 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "T $unitNo", 'phone' => '017'.random_int(10000000, 99999999), 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => "LS-$unitNo", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => '2025-01-01', 'end_date' => '2027-12-31', 'rent' => 10000, 'service_charge' => 500,
            'due_day' => 5, 'grace_days' => 3, 'status' => 'active',
        ]);
        $s = app(BillingService::class);

        return $s->issue($s->generateForLease($lease, $month, $this->owner));
    }

    private function spend(Building $b, float $amount, string $date, string $category = 'Lift', string $method = 'cash'): void
    {
        app(ExpenseService::class)->create([
            'building_id' => $b->id, 'category_id' => ExpenseCategory::where('name', $category)->value('id'),
            'date' => $date, 'description' => 'x', 'amount' => $amount, 'payment_method' => $method,
        ], $this->owner);
    }

    private function report(): LedgerReportService
    {
        return app(LedgerReportService::class);
    }

    private function d(string $date): Carbon
    {
        return Carbon::parse($date);
    }

    public function test_profit_and_loss_adds_income_and_takes_costs_in_the_period_only(): void
    {
        $this->bill($this->b1, 'A1', '2026-03');      // 10,500 income on its issue date (today)
        $issued = Bill::firstOrFail()->issue_date->toDateString();
        $this->spend($this->b1, 1500, $issued);
        $this->spend($this->b1, 900, '2020-01-01');  // outside the period

        $pl = $this->report()->profitLoss($this->owner, $this->d($issued)->startOfMonth(), $this->d($issued));

        $this->assertSame('10500.00', $pl['income']['total']);
        $this->assertSame('1500.00', $pl['expense']['total']);
        $this->assertSame('9000.00', $pl['net']);
        $this->assertSame(900000, $pl['net_cents']);
    }

    public function test_capital_spending_and_money_in_the_till_are_not_profit_or_loss(): void
    {
        $cat = ExpenseCategory::create(['name' => 'Generator', 'type' => 'capital', 'is_active' => true]);
        app(ExpenseService::class)->create([
            'building_id' => $this->b1->id, 'category_id' => $cat->id, 'date' => '2026-03-01', 'description' => 'gen', 'amount' => 50000, 'payment_method' => 'cash',
        ], $this->owner);
        $a = Account::system(['cash', 'capital']);
        app(LedgerService::class)->postManual('2026-03-01', 'capital in', [
            ['account_id' => $a['cash']->id, 'debit' => 100000], ['account_id' => $a['capital']->id, 'credit' => 100000],
        ], $this->owner);

        $pl = $this->report()->profitLoss($this->owner, $this->d('2026-01-01'), $this->d('2026-12-31'));

        $this->assertSame('0.00', $pl['net']);
        $this->assertSame([], $pl['expense']['rows']);
    }

    public function test_a_discount_reduces_the_income(): void
    {
        $floor = Floor::create(['building_id' => $this->b1->id, 'level_no' => 1, 'name' => '1st']);
        $unit = Unit::create(['building_id' => $this->b1->id, 'floor_id' => $floor->id, 'unit_no' => 'D1', 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => 'D', 'phone' => '01711111111', 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => 'LS-D', 'building_id' => $this->b1->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => '2025-01-01', 'end_date' => '2027-12-31', 'rent' => 10000, 'service_charge' => 0, 'due_day' => 5, 'grace_days' => 3, 'status' => 'active',
        ]);
        $s = app(BillingService::class);
        $s->issue($s->updateDraft($s->generateForLease($lease, '2026-03', $this->owner), ['discount' => 1000]));

        $pl = $this->report()->profitLoss($this->owner, today()->startOfYear(), today());

        $this->assertSame('9000.00', $pl['net']);
        $this->assertTrue(collect($pl['income']['rows'])->contains(fn ($r) => $r['amount'] === '-1000.00'));
    }

    public function test_building_by_building_shows_each_and_head_office_and_agrees_with_the_total(): void
    {
        $this->bill($this->b1, 'A1', '2026-03');
        $this->spend($this->b1, 1000, today()->toDateString());
        $this->spend($this->b2, 400, today()->toDateString());
        app(ExpenseService::class)->create([
            'building_id' => null, 'category_id' => ExpenseCategory::where('name', 'Lift')->value('id'),
            'date' => today()->toDateString(), 'description' => 'HO', 'amount' => 250, 'payment_method' => 'cash',
        ], $this->owner);

        $by = $this->report()->profitByBuilding($this->owner, today()->startOfYear(), today());
        $pl = $this->report()->profitLoss($this->owner, today()->startOfYear(), today());

        $this->assertSame(['B1', 'B2', null], array_column($by['rows'], 'name'));
        $this->assertSame('9500.00', $by['rows'][0]['net']);
        $this->assertSame('-400.00', $by['rows'][1]['net']);
        $this->assertSame('-250.00', $by['rows'][2]['net']);
        $this->assertSame($pl['net'], $by['totals']['net']);
    }

    public function test_a_restricted_user_sees_only_their_building_in_the_statements(): void
    {
        $this->bill($this->b1, 'A1', '2026-03');
        $this->spend($this->b2, 400, today()->toDateString());
        $acct = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $acct->buildings()->attach($this->b1->id);

        $by = $this->report()->profitByBuilding($acct, today()->startOfYear(), today());
        $this->assertSame(['B1'], array_column($by['rows'], 'name'));
        $this->assertSame('10500.00', $this->report()->profitLoss($acct, today()->startOfYear(), today())['net']);
    }

    public function test_the_balance_sheet_balances_through_a_whole_story(): void
    {
        $bill = $this->bill($this->b1, 'A1', '2026-03');
        $lease = $bill->lease ?? Lease::firstOrFail();
        app(PaymentService::class)->receive($lease->tenant, $this->b1->id, ['amount' => 6000, 'date' => today()->toDateString(), 'method' => 'bkash'], $this->owner);
        app(PaymentService::class)->receive($lease->tenant, $this->b1->id, ['amount' => 8000, 'date' => today()->toDateString(), 'method' => 'cash'], $this->owner);   // pays the rest, 3,500 stays as advance
        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 700, 'date' => today()->toDateString()]);
        $this->spend($this->b1, 1200, today()->toDateString(), 'Lift', 'bank');
        $this->spend($this->b1, 1200, '2024-06-01');   // an earlier year
        $cat = ExpenseCategory::create(['name' => 'Lift purchase', 'type' => 'capital', 'is_active' => true]);
        app(ExpenseService::class)->create(['building_id' => $this->b1->id, 'category_id' => $cat->id, 'date' => today()->toDateString(), 'description' => 'p', 'amount' => 3000, 'payment_method' => 'cash'], $this->owner);

        $sheet = $this->report()->balanceSheet($this->owner, today());

        $this->assertTrue($sheet['balanced'], 'difference '.$sheet['difference']);
        $this->assertSame('0.00', $sheet['difference']);
        $this->assertSame('-1200.00', $sheet['equity']['earlier']);
        $this->assertSame($sheet['liabilities_and_equity'], $sheet['assets']['total']);
        $this->assertTrue(collect($sheet['assets']['rows'])->contains(fn ($r) => $r['code'] === '1600' && $r['amount'] === '3000.00'));
        $this->assertTrue(collect($sheet['liabilities']['rows'])->contains(fn ($r) => $r['code'] === '2110' && $r['amount'] === '3500.00'));
    }

    public function test_the_sheet_on_an_earlier_day_ignores_what_came_later(): void
    {
        $this->spend($this->b1, 1000, '2026-02-01');
        $this->spend($this->b1, 500, '2026-04-01');

        $feb = $this->report()->balanceSheet($this->owner, $this->d('2026-03-01'));

        $this->assertSame('-1000.00', $feb['equity']['this_year']);
        $this->assertSame('-1000.00', $feb['assets']['total']);
        $this->assertTrue($feb['balanced']);
    }

    public function test_pages_and_permissions(): void
    {
        $this->bill($this->b1, 'A1', '2026-03');
        $care = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $care->buildings()->attach($this->b1->id);

        $this->actingAs($this->owner)->get('/accounting/profit-loss')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Ledger/ProfitLoss')->has('byBuilding.rows')->where('statement.income.total', '10500.00'));
        $this->actingAs($this->owner)->get('/accounting/profit-loss?building_id='.$this->b1->id.'&from=2026-01-01&to=2026-12-31')->assertOk()
            ->assertInertia(fn ($p) => $p->where('byBuilding', null));
        $this->actingAs($this->owner)->get('/accounting/balance-sheet?on=2026-12-31')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Ledger/BalanceSheet')->where('sheet.balanced', true));
        $this->actingAs($this->owner)->get('/accounting/profit-loss?from=garbage')->assertOk();

        $this->actingAs($care)->get('/accounting/profit-loss')->assertForbidden();
        $this->actingAs($care)->get('/accounting/balance-sheet')->assertForbidden();
    }
}
