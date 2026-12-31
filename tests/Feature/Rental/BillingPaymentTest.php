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
        $this->assertNotEmpty($page['props']['rows'][0]['items'][0]['bill_no']);
        $this->assertSame('d90_plus', $page['props']['rows'][0]['items'][0]['bucket']);

        Bill::query()->where('tenant_id', $lease->tenant_id)->update(['issue_date' => '2026-01-01']);

        $ledger = $this->actingAs($this->owner)->get("/rental/tenants/{$lease->tenant_id}/ledger")->assertOk()->viewData('page');
        $this->assertSame('10000.00', $ledger['props']['balance']);
        $this->assertSame('10000.00', $ledger['props']['statement']['balance']);
        $this->assertCount(2, $ledger['props']['statement']['rows']);

        $filtered = $this->actingAs($this->owner)->get("/rental/tenants/{$lease->tenant_id}/ledger?from=2026-01-06&to=2026-01-06")->assertOk()->viewData('page');
        $this->assertSame('13000.00', $filtered['props']['statement']['opening']);
        $this->assertSame('3000.00', $filtered['props']['statement']['paid']);
        $this->assertSame('10000.00', $filtered['props']['statement']['balance']);
        $this->assertCount(1, $filtered['props']['statement']['rows']);
        $this->assertSame('payment', $filtered['props']['statement']['rows'][0]['type']);

        $lease->deposits()->create(['type' => 'received', 'amount' => 5000, 'date' => '2026-01-02', 'method' => 'cash', 'note' => 'Security']);
        $withDeposit = $this->actingAs($this->owner)->get("/rental/tenants/{$lease->tenant_id}/ledger")->assertOk()->viewData('page');
        $this->assertSame('10000.00', $withDeposit['props']['statement']['balance']);
        $this->assertSame('5000.00', $withDeposit['props']['statement']['deposit_held']);
        $this->assertTrue(collect($withDeposit['props']['statement']['rows'])->contains(fn ($row) => $row['type'] === 'deposit' && $row['deposit'] === '5000.00'));
    }

    public function test_http_flow_generate_issue_all_and_receive(): void
    {
        $lease = $this->lease();

        $this->actingAs($this->owner)->post('/rental/bills/generate', ['building_id' => $this->building->id, 'tenant_id' => $lease->tenant_id, 'month' => '2026-04'])->assertRedirect();
        $this->actingAs($this->owner)->post('/rental/bills/issue-all', ['building_id' => $this->building->id, 'month' => '2026-04'])->assertRedirect();
        $bill = Bill::firstOrFail();
        $this->assertSame('issued', $bill->status);

        $this->actingAs($this->owner)->post('/rental/payments', [
            'building_id' => $this->building->id, 'tenant_id' => $lease->tenant_id, 'bill_id' => $bill->id,
            'amount' => 13000, 'date' => now()->toDateString(), 'method' => 'cash',
        ])->assertRedirect();

        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame(1, Payment::count());

        $paidPdf = $this->actingAs($this->owner)->get("/rental/bills/{$bill->id}/pdf")->assertOk();
        $this->assertStringContainsString('(PAID) Tj', $paidPdf->getContent());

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

    public function test_generate_bill_for_one_tenant_stays_draft_and_second_bill_notifies(): void
    {
        $lease = $this->lease();

        $this->actingAs($this->owner)->post('/rental/bills/generate', [
            'building_id' => $this->building->id,
            'tenant_id' => $lease->tenant_id,
            'month' => '2026-06',
        ])->assertRedirect(route('rental.bills.index', ['building_id' => $this->building->id, 'month' => '2026-06']));

        $bill = Bill::firstOrFail();
        $this->assertSame('draft', $bill->status);
        $this->assertSame($lease->tenant_id, $bill->tenant_id);

        $this->actingAs($this->owner)->from('/rental/bills/generate')->post('/rental/bills/generate', [
            'building_id' => $this->building->id,
            'tenant_id' => $lease->tenant_id,
            'month' => '2026-06',
        ])->assertRedirect('/rental/bills/generate')->assertSessionHas('error');

        $this->assertSame(1, Bill::count());
        $this->assertTrue($this->owner->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'bill_duplicate'));
    }

    public function test_pay_rent_alerts_the_tenant_and_the_alert_opens_make_payment(): void
    {
        $lease = $this->lease();
        $bill = $this->billing()->generateForLease($lease, '2026-07', $this->owner);
        $tenantUser = tap(User::factory()->create(), fn ($u) => $u->assignRole('customer_role'));
        $tenantUser->buildings()->attach($this->building->id);
        $lease->tenant->forceFill(['user_id' => $tenantUser->id])->save();

        $this->actingAs($this->owner)->post("/rental/bills/{$bill->id}/pay-request")->assertRedirect();

        $alert = $tenantUser->fresh()->notifications->first(fn ($n) => ($n->data['kind'] ?? '') === 'bill_pay');
        $this->assertNotNull($alert);
        $this->assertSame('issued', $bill->fresh()->status);
        $this->assertSame("/rental/payments/make?bill_id={$bill->id}", $alert->data['url']);

        $this->actingAs($tenantUser)->get(route('core.alerts.open', $alert->id))
            ->assertRedirect("/rental/payments/make?bill_id={$bill->id}");
        $this->actingAs($tenantUser)->get("/rental/payments/make?bill_id={$bill->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Payments/Create')
                ->where('customer', true)->where('selected.bill_id', $bill->id)->has('openBills', 1));

        // An alert saved before this page existed goes to the same place.
        $alert->forceFill(['data' => ['url' => "/rental/bills/{$bill->id}/pdf"] + $alert->data])->save();
        $this->actingAs($tenantUser)->get(route('core.alerts.open', $alert->id))
            ->assertRedirect("/rental/payments/make?bill_id={$bill->id}");

        $pdf = $this->actingAs($tenantUser)->get("/rental/bills/{$bill->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('Tenant A1', $pdf->getContent());
        $this->assertStringNotContainsString('(PAID) Tj', $pdf->getContent());
        $this->assertStringContainsString('Elegant Properties', $pdf->getContent());
        $this->assertStringContainsString('Address:', $pdf->getContent());
        $this->assertStringContainsString('/DCTDecode', $pdf->getContent());
    }

    public function test_generate_monthly_bills_once_from_lease_and_renewal_rent_and_draft_stays_editable(): void
    {
        $old = $this->lease('A1', ['rent' => 10000, 'end_date' => '2026-11-30']);
        $renewed = app(\Modules\Rental\Services\LeaseService::class)->create([
            'unit_id' => $old->unit_id,
            'tenant_id' => $old->tenant_id,
            'start_date' => '2026-12-01',
            'end_date' => '2027-11-30',
            'rent' => 12000,
            'service_charge' => 1000,
            'due_day' => 5,
            'grace_days' => 3,
            'status' => 'active',
        ], $this->owner, $old);
        $other = $this->lease('A2', ['rent' => 8000, 'service_charge' => 0]);

        $this->actingAs($this->owner)->post('/rental/bills/generate-monthly', [
            'building_id' => $this->building->id,
            'month' => '2026-12',
        ])->assertRedirect(route('rental.bills.index', ['building_id' => $this->building->id, 'month' => '2026-12']));

        $this->assertSame(2, Bill::count());
        $renewalBill = Bill::where('lease_id', $renewed->id)->firstOrFail();
        $this->assertSame('draft', $renewalBill->status);
        $this->assertSame('12000.00', $renewalBill->items()->where('kind', 'rent')->value('amount'));
        $this->assertSame('8000.00', Bill::where('lease_id', $other->id)->firstOrFail()->items()->where('kind', 'rent')->value('amount'));

        $this->actingAs($this->owner)->post('/rental/bills/generate-monthly', [
            'building_id' => $this->building->id,
            'month' => '2026-12',
        ])->assertRedirect();
        $this->assertSame(2, Bill::count());

        $item = $renewalBill->items()->where('kind', 'rent')->firstOrFail();
        $this->actingAs($this->owner)->put("/rental/bills/{$renewalBill->id}", [
            'discount' => 0,
            'due_date' => $renewalBill->due_date->toDateString(),
            'notes' => 'Adjusted',
            'items' => [['id' => $item->id, 'amount' => 11500]],
        ])->assertRedirect();

        $renewalBill->refresh();
        $this->assertSame('draft', $renewalBill->status);
        $this->assertSame('11500.00', $item->fresh()->amount);
        $this->assertSame('12500.00', $renewalBill->total);
    }

    public function test_selected_bills_convert_to_invoices_visible_to_the_tenant_and_printable(): void
    {
        $mine = $this->lease('A1');
        $other = $this->lease('A2');
        $myDraft = $this->billing()->generateForLease($mine, '2026-08', $this->owner);
        $otherDraft = $this->billing()->generateForLease($other, '2026-08', $this->owner);

        $tenantUser = tap(User::factory()->create(), fn ($u) => $u->assignRole('customer_role'));
        $tenantUser->buildings()->attach($this->building->id);
        $mine->tenant->forceFill(['user_id' => $tenantUser->id])->save();

        $this->actingAs($tenantUser)->get('/rental/invoices?month=2026-08')->assertOk()
            ->assertInertia(fn ($page) => $page->has('invoices.data', 0));
        $this->actingAs($tenantUser)->get("/rental/bills/{$myDraft->id}")->assertNotFound();

        $this->actingAs($this->owner)->post('/rental/bills/convert', ['ids' => [$myDraft->id, $otherDraft->id]])->assertRedirect();

        $myDraft->refresh();
        $this->assertSame('issued', $myDraft->status);
        $this->assertNotNull($myDraft->bill_no);

        $this->actingAs($this->owner)->get('/rental/invoices?month=2026-08')->assertOk()
            ->assertInertia(fn ($page) => $page->has('invoices.data', 2));

        $this->actingAs($tenantUser)->get('/rental/invoices?month=2026-08')->assertOk()
            ->assertInertia(fn ($page) => $page->has('invoices.data', 1)->where('invoices.data.0.id', $myDraft->id));
        $this->actingAs($tenantUser)->get("/rental/bills/{$otherDraft->id}")->assertForbidden();

        $pdf = $this->actingAs($tenantUser)->get("/rental/bills/{$myDraft->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $list = $this->actingAs($this->owner)->get('/rental/invoices/pdf?month=2026-08')->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', $list->getContent());
        $this->assertStringContainsString($myDraft->bill_no, $list->getContent());
        $this->assertStringContainsString('Elegant Properties', $list->getContent());
        $this->assertStringContainsString('Address:', $list->getContent());
        $this->assertStringContainsString('/DCTDecode', $list->getContent());
    }

    public function test_customer_makes_payment_for_own_open_bills_only(): void
    {
        $lease = $this->lease('A1');
        $other = $this->lease('A2');
        $jan = $this->issued($lease, '2026-01');
        $feb = $this->issued($lease, '2026-02'); // 13200 with late fee
        $foreign = $this->issued($other, '2026-01');
        $customer = tap(User::factory()->create(), fn ($u) => $u->assignRole('customer_role'));
        $customer->buildings()->attach($this->building->id);
        $lease->tenant->forceFill(['user_id' => $customer->id])->save();

        $this->actingAs($this->owner)->get('/rental/payments')->assertInertia(fn ($p) => $p->where('canMake', false)->where('canReceive', true));
        $this->actingAs($this->owner)->get('/rental/payments/make')->assertForbidden();
        $this->actingAs($customer)->get('/rental/payments')->assertInertia(fn ($p) => $p->where('canMake', true)->where('canReceive', false));
        $this->actingAs($customer)->get('/rental/payments/make')->assertOk()
            ->assertInertia(fn ($p) => $p->where('selected.tenant_id', $lease->tenant_id)->has('tenants', 1)->has('openBills', 2));
        $this->actingAs($customer)->get("/rental/payments/make?bill_id={$foreign->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->where('selected.bill_id', null)->where('notice.status', 'missing'));

        $pay = fn (array $over = []) => $this->actingAs($customer)->post('/rental/payments/make', $over + [
            'building_id' => $this->building->id, 'tenant_id' => $other->tenant_id, 'bill_id' => $feb->id,
            'amount' => 13200, 'date' => today()->toDateString(), 'method' => 'bkash', 'ref_no' => 'TX9',
        ]);

        $pay(['bill_id' => $foreign->id])->assertSessionHasErrors('bill_id');
        $pay(['amount' => 26201])->assertSessionHasErrors('amount');
        $pay(['method' => 'cheque'])->assertSessionHasErrors('method');
        $this->assertSame(0, Payment::count());

        $response = $pay();
        $payment = Payment::firstOrFail();
        $response->assertRedirect(route('rental.payments.show', $payment));
        $this->assertSame($lease->tenant_id, $payment->tenant_id);
        $this->assertSame(Payment::PENDING, $payment->status);
        $this->assertStringStartsWith('PRQ-', $payment->receipt_no);
        $this->assertSame('issued', $feb->fresh()->status);
        $this->assertSame('issued', $foreign->fresh()->status);
        $this->assertTrue($this->owner->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'payment_pending'));
        $this->actingAs($customer)->get(route('rental.payments.show', $payment))->assertOk()
            ->assertInertia(fn ($p) => $p->where('payment.status', 'pending')->where('canReview', false));
        $this->actingAs($customer)->post("/rental/payments/{$payment->id}/approve")->assertForbidden();

        // A second request cannot claim the same balance while the first is waiting.
        $pay(['bill_id' => null, 'amount' => 13001])->assertSessionHasErrors('amount');

        $this->actingAs($this->owner)->get(route('rental.payments.show', $payment))->assertOk()
            ->assertInertia(fn ($p) => $p->where('canReview', true)->where('canApprove', true));
        $this->actingAs($this->owner)->post("/rental/payments/{$payment->id}/approve")->assertRedirect();

        $payment->refresh();
        $this->assertSame('received', $payment->status);
        $this->assertMatchesRegularExpression('/^RC-\d{4}-\d{5}$/', $payment->receipt_no);
        $this->assertSame($this->owner->id, $payment->collected_by);
        $this->assertStringStartsWith('Paid by customer.', $payment->note);
        $this->assertSame('paid', $feb->fresh()->status);
        $this->assertSame('issued', $jan->fresh()->status);
        $this->assertTrue($customer->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'payment_approved'));

        $this->actingAs($this->owner)->post("/rental/payments/{$payment->id}/reverse", ['reason' => 'Not received'])->assertRedirect();
        $this->assertSame('issued', $feb->fresh()->status);

        $second = $pay(['bill_id' => $jan->id, 'amount' => 1000]);
        $waiting = Payment::query()->where('status', Payment::PENDING)->firstOrFail();
        $second->assertRedirect(route('rental.payments.show', $waiting));
        $this->actingAs($this->owner)->post("/rental/payments/{$waiting->id}/reject", ['reason' => 'Reference not found'])->assertRedirect();
        $this->assertSame(Payment::REJECTED, $waiting->fresh()->status);
        $this->assertSame('issued', $jan->fresh()->status);
        $this->assertTrue($customer->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'payment_rejected'));

        $this->actingAs($customer)->get("/rental/payments/make?bill_id={$feb->id}")
            ->assertInertia(fn ($p) => $p->where('selected.bill_id', $feb->id)->has('openBills', 2));
        $this->billing()->cancel($jan);
        $this->actingAs($customer)->get("/rental/payments/make?bill_id={$jan->id}")
            ->assertInertia(fn ($p) => $p->where('notice.status', 'cancelled')->has('openBills', 1));
    }

    public function test_invoice_pdf_watermark_follows_the_bill_status(): void
    {
        $this->travelTo('2026-08-01');
        $lease = $this->lease('A1');
        $bill = $this->billing()->generateForLease($lease, '2026-08', $this->owner);
        $pdf = fn () => $this->actingAs($this->owner)->get("/rental/bills/{$bill->id}/pdf")->assertOk()->getContent();

        $this->assertStringContainsString('(DRAFT) Tj', $pdf());

        $this->billing()->issue($bill);
        $this->assertStringContainsString('(ISSUED) Tj', $pdf());
        $this->assertStringContainsString('/GS1 gs', $this->actingAs($this->owner)->get('/rental/invoices/pdf?month=2026-08')->getContent());

        app(PaymentService::class)->receive($lease->tenant, $this->building->id, ['amount' => 3000, 'date' => '2026-08-01', 'method' => 'cash'], $this->owner);
        $this->assertStringContainsString('(PARTIALLY PAID) Tj', $pdf());

        $other = $this->issued($this->lease('A2'), '2026-08');
        $this->billing()->cancel($other);
        $this->assertStringContainsString('(CANCELLED) Tj', $this->actingAs($this->owner)->get("/rental/bills/{$other->id}/pdf")->getContent());

        $this->travelTo('2026-08-20');
        $this->assertStringContainsString('(OVERDUE) Tj', $pdf());
        $this->actingAs($this->owner)->get('/rental/invoices?month=2026-08&search=A1')->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoices.data.0.overdue', true));

        $mixed = $this->actingAs($this->owner)->get('/rental/invoices/pdf?month=2026-08')->getContent();
        $this->assertStringContainsString('(OVERDUE) Tj', $mixed);
        $this->assertStringContainsString('(CANCELLED) Tj', $mixed);
        $this->assertStringNotContainsString('/GS1 gs', $mixed);
    }
}
