<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Services\LedgerRegistry;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class AdvanceBillTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private Unit $unit;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $floor = Floor::create(['building_id' => $this->building->id, 'level_no' => 1, 'name' => '1st']);
        $this->unit = Unit::create(['building_id' => $this->building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1', 'base_rent' => 12000, 'status' => 'vacant']);
        $this->tenant = Tenant::create(['name' => 'Karim', 'phone' => '01700000000', 'type' => 'family']);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'unit_id' => $this->unit->id, 'tenant_id' => $this->tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'rent' => 12000, 'service_charge' => 1000, 'advance_amount' => 24000, 'advance_received' => false,
            'advance_adjust_rule' => 'refund_on_exit', 'increment_pct' => 5, 'increment_cycle_months' => 12,
            'due_day' => 5, 'grace_days' => 3, 'notice_period_days' => 60,
            'late_fee_type' => 'flat', 'late_fee_value' => 200, 'status' => 'active',
        ], $override);
    }

    public function test_new_lease_gets_a_separate_advance_bill_and_monthly_billing_still_works(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload())->assertRedirect();

        $lease = Lease::firstOrFail();
        $advance = Bill::query()->where('lease_id', $lease->id)->where('bill_kind', Bill::ADVANCE)->firstOrFail();

        $this->assertSame('issued', $advance->status);
        $this->assertSame('24000.00', $advance->total);
        $this->assertSame('2026-01', $advance->billing_month);
        $this->assertSame(0, $lease->depositBalanceCents());
        $this->assertSame('Advance amount', $advance->items()->value('description'));

        $monthly = app(BillingService::class)->generateForLease($lease, '2026-01', $this->owner);
        $this->assertNotNull($monthly);
        $this->assertSame(Bill::MONTHLY, $monthly->bill_kind);
        $this->assertSame(2, Bill::query()->where('lease_id', $lease->id)->count());
        $this->assertChecksAgree();
    }

    public function test_advance_received_now_still_holds_the_deposit_and_marks_the_bill_paid(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload(['advance_received' => true]))->assertRedirect();

        $lease = Lease::firstOrFail();
        $advance = Bill::query()->where('lease_id', $lease->id)->where('bill_kind', Bill::ADVANCE)->firstOrFail();

        $this->assertSame(2400000, $lease->depositBalanceCents());
        $this->assertSame('paid', $advance->status);
        $this->assertSame('0.00', $advance->balance);
        $this->assertChecksAgree();
    }

    public function test_paying_the_advance_bill_records_the_deposit_and_a_reversal_takes_it_back(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload())->assertRedirect();
        $lease = Lease::firstOrFail();
        $advance = Bill::query()->where('bill_kind', Bill::ADVANCE)->firstOrFail();

        $payment = app(PaymentService::class)->receive($lease->tenant, $this->building->id, [
            'amount' => 24000, 'date' => '2026-01-02', 'method' => 'cash', 'bill_id' => $advance->id,
        ], $this->owner);

        $this->assertSame('paid', $advance->fresh()->status);
        $this->assertSame(2400000, $lease->fresh()->depositBalanceCents());
        $this->assertChecksAgree();

        app(PaymentService::class)->reverse($payment, 'entered twice', $this->owner);

        $this->assertSame('issued', $advance->fresh()->status);
        $this->assertSame(0, $lease->fresh()->depositBalanceCents());
        $this->assertChecksAgree();
    }

    public function test_draft_lease_waits_until_activation_and_a_renewal_is_not_billed_again(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload(['status' => 'draft']))->assertRedirect();
        $lease = Lease::firstOrFail();
        $this->assertSame(0, Bill::query()->where('bill_kind', Bill::ADVANCE)->count());

        $this->actingAs($this->owner)->post("/rental/leases/{$lease->id}/activate")->assertRedirect();
        $this->assertSame(1, Bill::query()->where('bill_kind', Bill::ADVANCE)->count());

        $this->actingAs($this->owner)->post('/rental/leases', $this->payload([
            'parent_lease_id' => $lease->id, 'unit_id' => null, 'tenant_id' => null,
            'start_date' => '2027-01-01', 'end_date' => '2027-12-31',
        ]))->assertRedirect();

        $this->assertSame(1, Bill::query()->where('bill_kind', Bill::ADVANCE)->count());
    }

    public function test_zero_advance_creates_no_advance_bill(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload(['advance_amount' => 0]))->assertRedirect();

        $this->assertSame(0, Bill::query()->where('bill_kind', Bill::ADVANCE)->count());
    }

    private function assertChecksAgree(): void
    {
        foreach (app(LedgerRegistry::class)->checks() as $check) {
            $this->assertSame($check['records'], $check['books'], "Books and records differ for {$check['key']}");
        }
    }
}
