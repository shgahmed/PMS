<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\Organization;
use Modules\Core\Services\LedgerRegistry;
use Modules\Core\Services\LedgerReportService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\LeaseService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class LedgerFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private Floor $floor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->floor = Floor::create(['building_id' => $this->building->id, 'level_no' => 1, 'name' => '1st']);
    }

    private function lease(string $unitNo = 'A1'): Lease
    {
        $unit = Unit::create(['building_id' => $this->building->id, 'floor_id' => $this->floor->id, 'unit_no' => $unitNo, 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "Tenant $unitNo", 'phone' => '017'.random_int(10000000, 99999999), 'type' => 'family']);

        return Lease::create([
            'lease_no' => "LS-T-$unitNo", 'building_id' => $this->building->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'rent' => 12000, 'service_charge' => 1000,
            'due_day' => 5, 'grace_days' => 3, 'status' => 'active', 'late_fee_rule' => ['type' => 'flat', 'value' => 200],
        ]);
    }

    private function issued(Lease $lease, string $month): Bill
    {
        $b = app(BillingService::class);

        return $b->issue($b->generateForLease($lease, $month, $this->owner));
    }

    private function books(string $key): int
    {
        return app(LedgerReportService::class)->balanceOf($key);
    }

    private function assertChecksAgree(): void
    {
        foreach (app(LedgerRegistry::class)->checks() as $check) {
            $this->assertSame($check['records'], $check['books'], "Books and records differ for {$check['key']}");
        }
        $tb = app(LedgerReportService::class)->trialBalance($this->owner, Carbon::parse('2000-01-01'), Carbon::parse('2100-01-01'));
        $this->assertTrue($tb['balanced']);
    }

    public function test_a_draft_bill_is_not_in_the_books_an_issued_one_is(): void
    {
        $lease = $this->lease();
        $draft = app(BillingService::class)->generateForLease($lease, '2026-03', $this->owner);
        $this->assertSame(0, JournalEntry::count());

        app(BillingService::class)->issue($draft);

        $this->assertSame(1300000, $this->books('ar'));
        $this->assertSame(1200000, $this->books('rent'));
        $this->assertSame(100000, $this->books('service'));
        $this->assertChecksAgree();
    }

    public function test_a_discount_is_shown_on_its_own_line(): void
    {
        $lease = $this->lease();
        $bills = app(BillingService::class);
        $draft = $bills->generateForLease($lease, '2026-03', $this->owner);
        $bills->issue($bills->updateDraft($draft, ['discount' => 500]));

        $this->assertSame(1250000, $this->books('ar'));
        $this->assertSame(-50000, $this->books('discount'));   // a contra-income: it takes from the income
        $this->assertChecksAgree();
    }

    public function test_payment_then_allocation_moves_money_from_advance_to_receivable(): void
    {
        $lease = $this->lease();
        $this->issued($lease, '2026-03');

        app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 5000, 'date' => '2026-03-04', 'method' => 'bkash'], $this->owner);

        $this->assertSame(500000, $this->books('mobile'));
        $this->assertSame(800000, $this->books('ar'));
        $this->assertSame(0, $this->books('advances'));
        $this->assertChecksAgree();
    }

    public function test_overpayment_stays_as_advance_until_the_next_bill_is_issued(): void
    {
        $lease = $this->lease();
        $this->issued($lease, '2026-01');
        app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 20000, 'date' => '2026-01-04', 'method' => 'cash'], $this->owner);

        $this->assertSame(700000, $this->books('advances'));
        $this->assertSame(0, $this->books('ar'));
        $this->assertChecksAgree();

        $this->issued($lease, '2026-02');
        // the 7,000 advance was used against the 13,000 bill, 6,000 is still to come
        $this->assertSame(0, $this->books('advances'));
        $this->assertSame(600000, $this->books('ar'));
        $this->assertChecksAgree();
    }

    public function test_reversing_a_payment_takes_receipt_and_allocation_out_of_the_books(): void
    {
        $lease = $this->lease();
        $this->issued($lease, '2026-03');
        $payment = app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 13000, 'date' => '2026-03-04', 'method' => 'cash'], $this->owner);
        $this->assertSame(0, $this->books('ar'));

        app(PaymentService::class)->reverse($payment, 'bounced', $this->owner);

        $this->assertSame(0, $this->books('cash'));
        $this->assertSame(1300000, $this->books('ar'));
        $this->assertSame(0, $this->books('advances'));
        $this->assertChecksAgree();
    }

    public function test_cancelling_an_unpaid_bill_takes_the_income_back(): void
    {
        $lease = $this->lease();
        $bill = $this->issued($lease, '2026-03');

        app(BillingService::class)->cancel($bill, 'wrong tenant', $this->owner);

        $this->assertSame(0, $this->books('ar'));
        $this->assertSame(0, $this->books('rent'));
        $this->assertChecksAgree();
    }

    public function test_other_income_goes_to_its_own_account(): void
    {
        OtherIncome::create(['building_id' => $this->building->id, 'source' => 'parking', 'amount' => 2500, 'date' => '2026-03-10', 'created_by' => $this->owner->id]);

        $this->assertSame(250000, $this->books('cash'));
        $this->assertSame(250000, $this->books('inc_parking'));
    }

    public function test_deposit_is_a_liability_and_settlement_through_it_keeps_the_books_straight(): void
    {
        $lease = $this->lease();
        app(LeaseService::class)->recordDeposit($lease, ['type' => 'received', 'amount' => 20000, 'date' => '2026-01-01', 'method' => 'cash'], $this->owner);
        $this->assertSame(2000000, $this->books('deposits'));
        $this->assertSame(2000000, $this->books('cash'));

        $this->issued($lease, '2026-03');
        app(LeaseService::class)->recordDeposit($lease, ['type' => 'adjusted', 'amount' => 13000, 'date' => '2026-03-31', 'note' => 'Applied to unpaid dues'], $this->owner);
        app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 13000, 'date' => '2026-03-31', 'method' => 'deposit'], $this->owner);

        $this->assertSame(700000, $this->books('deposits'));
        $this->assertSame(0, $this->books('ar'));

        app(LeaseService::class)->recordDeposit($lease, ['type' => 'forfeited', 'amount' => 2000, 'date' => '2026-04-01', 'note' => 'Damage'], $this->owner);
        app(LeaseService::class)->recordDeposit($lease, ['type' => 'refunded', 'amount' => 5000, 'date' => '2026-04-02', 'method' => 'bank'], $this->owner);

        $this->assertSame(0, $this->books('deposits'));
        $this->assertSame(200000, $this->books('forfeit'));
        $this->assertSame(2000000, $this->books('cash'));
        $this->assertSame(-500000, $this->books('bank'));
        $this->assertChecksAgree();
    }

    public function test_rebuild_from_nothing_gives_the_same_books(): void
    {
        $lease = $this->lease();
        $this->issued($lease, '2026-03');
        app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 6000, 'date' => '2026-03-04', 'method' => 'cash'], $this->owner);
        OtherIncome::create(['building_id' => $this->building->id, 'source' => 'parking', 'amount' => 100, 'date' => '2026-03-10']);

        $before = [$this->books('ar'), $this->books('cash'), $this->books('rent'), $this->books('inc_parking')];

        Artisan::call('ledger:rebuild', ['--fresh' => true]);

        $this->assertSame($before, [$this->books('ar'), $this->books('cash'), $this->books('rent'), $this->books('inc_parking')]);
        $this->assertChecksAgree();
    }
}
