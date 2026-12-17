<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\ChargeType;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class BillingPaymentTest extends TestCase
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

    private function lease(string $unitNo = 'A1', array $override = []): Lease
    {
        $unit = Unit::create(['building_id' => $this->building->id, 'floor_id' => $this->floor->id, 'unit_no' => $unitNo, 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "Tenant $unitNo", 'phone' => '017'.random_int(10000000, 99999999), 'type' => 'family']);

        return Lease::create(array_merge([
            'lease_no' => "LS-T-$unitNo", 'building_id' => $this->building->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'rent' => 12000, 'service_charge' => 1000,
            'due_day' => 5, 'grace_days' => 3, 'status' => 'active',
            'late_fee_rule' => ['type' => 'flat', 'value' => 200],
        ], $override));
    }

    private function billing(): BillingService
    {
        return app(BillingService::class);
    }

    private function issued(Lease $lease, string $month): Bill
    {
        return $this->billing()->issue($this->billing()->generateForLease($lease, $month, $this->owner));
    }

    public function test_generates_one_draft_per_lease_and_month(): void
    {
        $lease = $this->lease();

        $first = $this->billing()->generateForBuilding($this->building, '2026-03', $this->owner);
        $second = $this->billing()->generateForBuilding($this->building, '2026-03', $this->owner);

        $this->assertSame(['created' => 1, 'skipped' => 0], $first);
        $this->assertSame(['created' => 0, 'skipped' => 1], $second);

        $bill = Bill::firstOrFail();
        $this->assertSame('draft', $bill->status);
        $this->assertNull($bill->bill_no);
        $this->assertSame('13000.00', $bill->total);
        $this->assertSame('2026-03-05', $bill->due_date->toDateString());
        $this->assertCount(2, $bill->items);
    }

    public function test_pro_rata_for_mid_month_start_and_includes_fixed_charges(): void
    {
        $lease = $this->lease('A1', ['start_date' => '2026-03-16']);
        $lease->charges()->create(['charge_type_id' => ChargeType::where('code', 'gas')->value('id'), 'amount' => 930]);

        $bill = $this->billing()->generateForLease($lease, '2026-03', $this->owner);

        // 16 of 31 days
        $this->assertSame('6193.55', $bill->items()->where('kind', 'rent')->value('amount'));
        $this->assertSame('516.13', $bill->items()->where('kind', 'service')->value('amount'));
        $this->assertSame('480.00', $bill->items()->where('kind', 'charge')->value('amount'));
    }

    public function test_leases_not_overlapping_the_month_get_no_bill(): void
    {
        $this->lease('A1', ['start_date' => '2026-06-01']);

        $this->assertSame(['created' => 0, 'skipped' => 0], $this->billing()->generateForBuilding($this->building, '2026-03', $this->owner));
    }

    public function test_issue_numbers_locks_and_updates_totals(): void
    {
        $lease = $this->lease();
        $draft = $this->billing()->generateForLease($lease, '2026-03', $this->owner);

        $updated = $this->billing()->updateDraft($draft, ['discount' => 500, 'due_date' => '2026-03-10', 'notes' => 'Festival']);
        $this->assertSame('12500.00', $updated->total);

        $bill = $this->billing()->issue($updated);
        $this->assertMatchesRegularExpression('/^INV-\d{4}-00001$/', $bill->bill_no);
        $this->assertSame('issued', $bill->status);
        $this->assertTrue($bill->is_locked);

        $second = $this->issued($this->lease('A2'), '2026-03');
        $this->assertMatchesRegularExpression('/^INV-\d{4}-00002$/', $second->bill_no);

        // locked bills cannot be edited
        $this->actingAs($this->owner)->put("/rental/bills/{$bill->id}", ['discount' => 0, 'due_date' => '2026-03-05'])->assertSessionHasErrors('status');
    }

    public function test_payment_allocates_oldest_due_first_and_handles_partial_then_full(): void
    {
        $lease = $this->lease();
        $jan = $this->issued($lease, '2026-01');
        $feb = $this->issued($lease, '2026-02');

        $payments = app(PaymentService::class);
        $p1 = $payments->receive($lease->tenant, $this->building->id, ['amount' => 15000, 'date' => '2026-02-10', 'method' => 'cash'], $this->owner);

        $this->assertMatchesRegularExpression('/^RC-\d{4}-00001$/', $p1->receipt_no);
        $this->assertSame('paid', $jan->fresh()->status);
        $this->assertSame('partial', $feb->fresh()->status);
        // Feb bill = 13000 + 200 late fee on unpaid Jan, so 2000 paid leaves 11200
        $this->assertSame('11200.00', $feb->fresh()->balance);
        $this->assertSame('0.00', $p1->advance_credit);

        $p2 = $payments->receive($lease->tenant, $this->building->id, ['amount' => 11200, 'date' => '2026-02-11', 'method' => 'bkash', 'ref_no' => 'TX1'], $this->owner);
        $this->assertSame('paid', $feb->fresh()->status);
        $this->assertSame('0.00', $p2->advance_credit);
    }

    public function test_overpayment_becomes_advance_credit_and_pays_next_bill_when_issued(): void
    {
        $lease = $this->lease();
        $jan = $this->issued($lease, '2026-01');

        $payment = app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 20000, 'date' => '2026-01-04', 'method' => 'cash'], $this->owner);
        $this->assertSame('7000.00', $payment->advance_credit);

        $feb = $this->issued($lease, '2026-02');

        $this->assertSame('paid', $jan->fresh()->status);
        $this->assertSame('partial', $feb->fresh()->status);
        $this->assertSame('6000.00', $feb->fresh()->balance);
        $this->assertSame('0.00', $payment->fresh()->advance_credit);
        $this->assertSame('20000.00', $payment->fresh()->allocated_amount);
    }

    public function test_reversal_reopens_the_bills(): void
    {
        $lease = $this->lease();
        $bill = $this->issued($lease, '2026-01');
        $payment = app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 13000, 'date' => '2026-01-04', 'method' => 'cash'], $this->owner);
        $this->assertSame('paid', $bill->fresh()->status);

        $this->actingAs($this->owner)->post("/rental/payments/{$payment->id}/reverse", ['reason' => 'Wrong tenant'])->assertRedirect();

        $this->assertSame('reversed', $payment->fresh()->status);
        $this->assertSame('issued', $bill->fresh()->status);
        $this->assertSame('13000.00', $bill->fresh()->balance);

        // cannot reverse twice
        $this->actingAs($this->owner)->post("/rental/payments/{$payment->id}/reverse", ['reason' => 'again'])->assertSessionHasErrors('status');
    }

    public function test_late_fee_is_charged_once_on_the_next_bill(): void
    {
        $lease = $this->lease();
        $jan = $this->issued($lease, '2026-01'); // due 2026-01-05, long overdue "today"

        $feb = $this->billing()->generateForLease($lease, '2026-02', $this->owner);
        $this->assertSame('200.00', $feb->late_fee);
        $this->assertSame('13200.00', $feb->total);
        $this->assertSame('13000.00', $feb->previous_due);

        $this->billing()->issue($feb);
        $this->assertTrue($jan->fresh()->late_fee_assessed);

        $mar = $this->billing()->generateForLease($lease, '2026-03', $this->owner);
        // March only penalises February (also overdue); January is never charged twice
        $lateItems = $mar->items()->where('kind', 'late_fee')->get();
        $this->assertCount(1, $lateItems);
        $this->assertSame($feb->id, (int) $lateItems->first()->ref_bill_id);
    }

    public function test_draft_can_be_discarded_and_unpaid_issued_bill_cancelled(): void
    {
        $lease = $this->lease();
        $draft = $this->billing()->generateForLease($lease, '2026-03', $this->owner);
        $this->actingAs($this->owner)->delete("/rental/bills/{$draft->id}")->assertRedirect();
        $this->assertDatabaseMissing('rental_bills', ['id' => $draft->id]);

        $bill = $this->issued($lease, '2026-03');
        $this->actingAs($this->owner)->post("/rental/bills/{$bill->id}/cancel")->assertRedirect();
        $this->assertSame('cancelled', $bill->fresh()->status);
    }

    public function test_due_board_and_ledger_render(): void
    {
        $lease = $this->lease();
        $this->issued($lease, '2026-01');
        app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 3000, 'date' => '2026-01-06', 'method' => 'cash'], $this->owner);

        $page = $this->actingAs($this->owner)->get('/rental/due')->assertOk()->viewData('page');
        $this->assertSame('10000.00', $page['props']['totals']['total']);
        $this->assertSame('10000.00', $page['props']['totals']['d90_plus']);

        $ledger = $this->actingAs($this->owner)->get("/rental/tenants/{$lease->tenant_id}/ledger")->assertOk()->viewData('page');
        $this->assertSame('10000.00', $ledger['props']['balance']);
    }

    public function test_http_flow_generate_issue_all_and_receive(): void
    {
        $lease = $this->lease();

        $this->actingAs($this->owner)->post('/rental/bills/generate', ['building_id' => $this->building->id, 'month' => '2026-04'])->assertRedirect();
        $this->actingAs($this->owner)->post('/rental/bills/issue-all', ['building_id' => $this->building->id, 'month' => '2026-04'])->assertRedirect();
        $bill = Bill::firstOrFail();
        $this->assertSame('issued', $bill->status);

        $this->actingAs($this->owner)->post('/rental/payments', [
            'building_id' => $this->building->id, 'tenant_id' => $lease->tenant_id, 'bill_id' => $bill->id,
            'amount' => 13000, 'date' => now()->toDateString(), 'method' => 'cash',
        ])->assertRedirect();

        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame(1, Payment::count());

        $this->actingAs($this->owner)->get('/rental/bills?month=2026-04')->assertOk();
        $this->actingAs($this->owner)->get("/rental/bills/{$bill->id}")->assertOk();
        $this->actingAs($this->owner)->get('/rental/payments')->assertOk();
        $this->actingAs($this->owner)->get('/rental/payments/create?building_id='.$this->building->id.'&tenant_id='.$lease->tenant_id)->assertOk();
    }

    public function test_roles_caretaker_collects_but_cannot_generate_or_reverse(): void
    {
        $lease = $this->lease();
        $bill = $this->issued($lease, '2026-04');

        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->building->id);

        $this->actingAs($caretaker)->post('/rental/payments', [
            'building_id' => $this->building->id, 'tenant_id' => $lease->tenant_id,
            'amount' => 1000, 'date' => now()->toDateString(), 'method' => 'cash',
        ])->assertRedirect();

        $payment = Payment::firstOrFail();
        $this->actingAs($caretaker)->post("/rental/payments/{$payment->id}/reverse", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($caretaker)->post('/rental/bills/generate', ['building_id' => $this->building->id, 'month' => '2026-05'])->assertForbidden();
        $this->actingAs($caretaker)->get('/rental/due')->assertForbidden();
    }
}
