<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Tests\TestCase;

class VendorLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $manager;

    private User $otherAccountant;

    private Building $b1;

    private Building $b2;

    private Vendor $vendor;

    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-20 10:00:00');
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->accountant = $this->staff('accountant', $this->b1);
        $this->otherAccountant = $this->staff('accountant', $this->b2);
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->vendor = Vendor::create(['name' => 'Rahim Traders', 'type' => 'supplier', 'is_active' => true]);
        $this->category = ExpenseCategory::where('name', 'Lift')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, Building $b): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach($b->id);

        return $u;
    }

    private function bill(array $over = []): VendorBill
    {
        return VendorBill::create($over + [
            'vendor_id' => $this->vendor->id, 'building_id' => $this->b1->id, 'bill_no' => 'INV-1', 'bill_date' => '2027-01-05',
            'due_date' => '2027-01-31', 'amount' => 10000, 'description' => 'Cement', 'status' => 'open', 'created_by' => $this->owner->id,
        ]);
    }

    private function pay(User $by, VendorBill $bill, float $amount, array $over = [])
    {
        return $this->actingAs($by)->post(route('core.expenses.store'), $over + [
            'building_id' => $bill->building_id, 'category_id' => $this->category->id, 'vendor_id' => $bill->vendor_id, 'vendor_bill_id' => $bill->id,
            'date' => '2027-01-18', 'amount' => $amount, 'payment_method' => 'bank',
        ]);
    }

    private function billPayload(array $over = []): array
    {
        return $over + [
            'vendor_id' => $this->vendor->id, 'building_id' => $this->b1->id, 'bill_no' => 'V-77', 'bill_date' => '2027-01-10',
            'due_date' => '2027-02-10', 'amount' => 5000, 'description' => 'Paint',
        ];
    }

    // ---- bills ---------------------------------------------------------------

    public function test_an_accountant_records_a_bill_for_a_building_they_see(): void
    {
        $this->actingAs($this->accountant)->post(route('core.payables.store'), $this->billPayload())->assertRedirect()->assertSessionHasNoErrors();

        $b = VendorBill::firstOrFail();
        $this->assertSame('open', $b->status);
        $this->assertSame($this->accountant->id, $b->created_by);
        $this->assertSame(0, Expense::count());   // a bill is not an expense
    }

    public function test_building_rules(): void
    {
        $this->actingAs($this->accountant)->post(route('core.payables.store'), $this->billPayload(['building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('core.payables.store'), $this->billPayload(['building_id' => null]))->assertSessionHasErrors('building_id');
        $this->actingAs($this->owner)->post(route('core.payables.store'), $this->billPayload(['building_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull(VendorBill::first()->building_id);
    }

    public function test_validation(): void
    {
        $this->actingAs($this->owner);
        $this->post(route('core.payables.store'), $this->billPayload(['amount' => 0]))->assertSessionHasErrors('amount');
        $this->post(route('core.payables.store'), $this->billPayload(['bill_date' => '2027-02-01']))->assertSessionHasErrors('bill_date');
        $this->post(route('core.payables.store'), $this->billPayload(['due_date' => '2027-01-01']))->assertSessionHasErrors('due_date');
        $this->post(route('core.payables.store'), $this->billPayload(['vendor_id' => 9999]))->assertSessionHasErrors('vendor_id');
        $this->assertSame(0, VendorBill::count());

        $this->vendor->update(['is_active' => false]);
        $this->post(route('core.payables.store'), $this->billPayload())->assertSessionHasErrors('vendor_id');
    }

    public function test_only_people_who_manage_vendors_get_in_and_each_sees_their_own_buildings(): void
    {
        $mine = $this->bill();
        $theirs = $this->bill(['building_id' => $this->b2->id, 'bill_no' => 'X']);
        $head = $this->bill(['building_id' => null, 'bill_no' => 'H']);

        $this->actingAs($this->manager)->get(route('core.payables.index'))->assertForbidden();

        $this->actingAs($this->accountant)->get(route('core.payables.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('rows.0.id', $mine->id)->where('totals.owed', '10000.00'));
        $this->actingAs($this->accountant)->get(route('core.payables.show', $theirs))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('core.payables.show', $head))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('core.payables.cancel', $theirs), ['reason' => 'x'])->assertForbidden();

        $this->actingAs($this->owner)->get(route('core.payables.index'))->assertInertia(fn ($p) => $p->has('rows', 3)->where('totals.owed', '30000.00'));
    }

    // ---- paying a bill -------------------------------------------------------

    public function test_a_payment_is_an_expense_that_points_to_the_bill(): void
    {
        $bill = $this->bill();

        $this->pay($this->accountant, $bill, 4000)->assertSessionHasNoErrors();

        $e = Expense::firstOrFail();
        $this->assertSame($bill->id, $e->vendor_bill_id);
        $this->assertSame('approved', $e->status);
        $this->assertSame(600000, $bill->fresh()->balanceCents());

        $this->actingAs($this->accountant)->get(route('core.payables.show', $bill))
            ->assertInertia(fn ($p) => $p->where('bill.paid', '4000.00')->where('bill.balance', '6000.00')->where('bill.state', 'partial')->has('payments', 1));
    }

    public function test_it_is_paid_in_full_and_cannot_be_overpaid(): void
    {
        $bill = $this->bill();
        $this->pay($this->accountant, $bill, 4000);

        $this->pay($this->accountant, $bill, 6000.01)->assertSessionHasErrors('amount');
        $this->pay($this->accountant, $bill, 6000)->assertSessionHasNoErrors();

        $this->assertSame(0, $bill->fresh()->balanceCents());
        $this->actingAs($this->accountant)->get(route('core.payables.show', $bill))->assertInertia(fn ($p) => $p->where('bill.state', 'paid')->where('canPay', false));
        $this->pay($this->accountant, $bill, 1)->assertSessionHasErrors('amount');
        $this->assertSame(2, Expense::count());
    }

    public function test_a_payment_waiting_for_approval_already_counts_so_the_bill_is_not_paid_twice(): void
    {
        config(['cpms.expense_approval_limit' => 100]);
        $bill = $this->bill();

        // a manager may create expenses but not approve them: it stays pending
        $this->pay($this->manager, $bill, 8000)->assertSessionHasNoErrors();
        $this->assertSame('pending', Expense::first()->status);

        $this->pay($this->accountant, $bill, 2500)->assertSessionHasErrors('amount');   // only 2000 left
        $this->assertSame(1000000, $bill->fresh()->balanceCents());                       // but we still owe all of it until approved

        $this->actingAs($this->accountant)->post(route('core.expenses.approve', Expense::first()));
        $this->assertSame(200000, $bill->fresh()->balanceCents());
    }

    public function test_a_rejected_or_cancelled_payment_gives_the_amount_back_to_the_bill(): void
    {
        $bill = $this->bill();
        $this->pay($this->accountant, $bill, 10000);
        $this->assertSame(0, $bill->fresh()->remainingCents());

        $this->actingAs($this->accountant)->post(route('core.expenses.cancel', Expense::first()), ['reason' => 'wrong account'])->assertSessionHasNoErrors();

        $this->assertSame(1000000, $bill->fresh()->remainingCents());
        $this->assertSame(1000000, $bill->fresh()->balanceCents());
    }

    public function test_the_payment_must_match_the_vendor_and_building_of_the_bill_and_the_bill_must_be_open(): void
    {
        $bill = $this->bill();
        $other = Vendor::create(['name' => 'Other', 'type' => 'supplier', 'is_active' => true]);

        $this->pay($this->owner, $bill, 100, ['vendor_id' => $other->id])->assertSessionHasErrors('vendor_id');
        $this->pay($this->owner, $bill, 100, ['building_id' => $this->b2->id])->assertSessionHasErrors('building_id');

        $bill->update(['status' => 'cancelled']);
        $this->pay($this->owner, $bill, 100)->assertSessionHasErrors('vendor_bill_id');
        $this->assertSame(0, Expense::count());
    }

    public function test_one_cannot_pay_a_bill_of_a_building_they_do_not_see(): void
    {
        $theirs = $this->bill(['building_id' => $this->b2->id]);

        $this->pay($this->accountant, $theirs, 100, ['building_id' => $this->b1->id])->assertForbidden();
        $this->actingAs($this->accountant)->get(route('core.expenses.create', ['bill' => $theirs->id]))->assertNotFound();
    }

    public function test_editing_a_pending_payment_is_checked_against_what_is_left_excluding_itself(): void
    {
        config(['cpms.expense_approval_limit' => 100]);
        $bill = $this->bill();
        $this->pay($this->manager, $bill, 6000);
        $e = Expense::firstOrFail();

        $payload = ['building_id' => $this->b1->id, 'category_id' => $this->category->id, 'vendor_id' => $this->vendor->id, 'vendor_bill_id' => $bill->id,
            'date' => '2027-01-18', 'payment_method' => 'bank'];

        $this->actingAs($this->manager)->put(route('core.expenses.update', $e), $payload + ['amount' => 10000])->assertSessionHasNoErrors();   // 10000 in total is fine
        $this->actingAs($this->manager)->put(route('core.expenses.update', $e), $payload + ['amount' => 10001])->assertSessionHasErrors('amount');
        $this->assertSame('10000.00', (string) $e->fresh()->amount);
    }

    public function test_the_pay_form_is_filled_from_the_bill(): void
    {
        $bill = $this->bill();
        $this->pay($this->accountant, $bill, 2500);

        $this->actingAs($this->accountant)->get(route('core.expenses.create', ['bill' => $bill->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('bill.id', $bill->id)->where('bill.vendor_id', $this->vendor->id)->where('bill.left', '7500.00'));
        $this->actingAs($this->accountant)->get(route('core.expenses.create'))->assertInertia(fn ($p) => $p->where('bill', null));

        $bill->update(['status' => 'cancelled']);
        $this->actingAs($this->accountant)->get(route('core.expenses.create', ['bill' => $bill->id]))->assertNotFound();
    }

    // ---- states, edit, cancel -----------------------------------------------

    public function test_states_open_partial_paid_overdue_and_cancelled(): void
    {
        $open = $this->bill(['bill_no' => 'A']);
        $partial = $this->bill(['bill_no' => 'B']);
        $paid = $this->bill(['bill_no' => 'C']);
        $late = $this->bill(['bill_no' => 'D', 'due_date' => '2027-01-10']);
        $cancelled = $this->bill(['bill_no' => 'E', 'status' => 'cancelled']);
        $this->pay($this->owner, $partial, 1000);
        $this->pay($this->owner, $paid, 10000);

        $states = fn ($q = []) => $this->actingAs($this->owner)->get(route('core.payables.index', $q))->viewData('page')['props']['rows'];
        $byNo = collect($states())->pluck('state', 'bill_no');

        $this->assertSame('open', $byNo['A']);
        $this->assertSame('partial', $byNo['B']);
        $this->assertSame('paid', $byNo['C']);
        $this->assertSame('overdue', $byNo['D']);
        $this->assertSame('cancelled', $byNo['E']);
        $this->assertCount(1, $states(['state' => 'overdue']));
        $this->assertSame('D', $states(['state' => 'overdue'])[0]['bill_no']);

        // owed = A 10000 + B 9000 + D 10000 (the paid and the cancelled owe nothing)
        $this->actingAs($this->owner)->get(route('core.payables.index'))->assertInertia(fn ($p) => $p->where('totals.owed', '29000.00')->where('totals.overdue', '10000.00')->where('totals.bills', 3));
    }

    public function test_a_bill_with_payments_keeps_its_vendor_and_cannot_drop_below_what_is_paid(): void
    {
        $bill = $this->bill();
        $this->pay($this->owner, $bill, 4000);
        $other = Vendor::create(['name' => 'Other', 'type' => 'supplier', 'is_active' => true]);

        $this->actingAs($this->owner)->put(route('core.payables.update', $bill), $this->billPayload(['vendor_id' => $other->id, 'amount' => 10000]))->assertSessionHasErrors('vendor_id');
        $this->actingAs($this->owner)->put(route('core.payables.update', $bill), $this->billPayload(['amount' => 3999]))->assertSessionHasErrors('amount');
        $this->actingAs($this->owner)->put(route('core.payables.update', $bill), $this->billPayload(['amount' => 12000, 'building_id' => $this->b1->id]))->assertSessionHasNoErrors();

        $this->assertSame('12000.00', (string) $bill->fresh()->amount);
    }

    public function test_a_bill_without_payments_can_change_vendor_and_a_cancelled_one_is_frozen(): void
    {
        $bill = $this->bill();
        $other = Vendor::create(['name' => 'Other', 'type' => 'supplier', 'is_active' => true]);

        $this->actingAs($this->owner)->put(route('core.payables.update', $bill), $this->billPayload(['vendor_id' => $other->id]))->assertSessionHasNoErrors();
        $this->assertSame($other->id, $bill->fresh()->vendor_id);

        $this->actingAs($this->owner)->post(route('core.payables.cancel', $bill), ['reason' => 'duplicate'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $bill->fresh()->status);
        $this->actingAs($this->owner)->put(route('core.payables.update', $bill), $this->billPayload())->assertSessionHasErrors('status');
        $this->actingAs($this->owner)->get(route('core.payables.edit', $bill))->assertForbidden();
    }

    public function test_a_bill_with_payments_cannot_be_cancelled_until_they_are_cancelled(): void
    {
        $bill = $this->bill();
        $this->pay($this->owner, $bill, 1000);

        $this->actingAs($this->owner)->post(route('core.payables.cancel', $bill), ['reason' => 'oops'])->assertSessionHasErrors('status');
        $this->assertSame('open', $bill->fresh()->status);

        $this->actingAs($this->owner)->post(route('core.expenses.cancel', Expense::first()), ['reason' => 'oops']);
        $this->actingAs($this->owner)->post(route('core.payables.cancel', $bill), ['reason' => 'oops'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $bill->fresh()->status);
    }

    // ---- the ledger ----------------------------------------------------------

    public function test_the_ledger_runs_a_balance_over_bills_and_payments(): void
    {
        $b1 = $this->bill(['bill_no' => 'B-1', 'bill_date' => '2027-01-02', 'amount' => 10000, 'due_date' => '2027-01-31']);
        $b2 = $this->bill(['bill_no' => 'B-2', 'bill_date' => '2027-01-08', 'amount' => 5000, 'due_date' => '2027-01-15']);
        $this->pay($this->owner, $b1, 4000, ['date' => '2027-01-10']);
        $this->pay($this->owner, $b2, 1000, ['date' => '2027-01-12']);
        // bought and paid on the spot: listed, but not a debt
        $this->actingAs($this->owner)->post(route('core.expenses.store'), [
            'building_id' => $this->b1->id, 'category_id' => $this->category->id, 'vendor_id' => $this->vendor->id, 'date' => '2027-01-14', 'amount' => 700, 'payment_method' => 'cash',
        ]);
        // not approved, cancelled bills and other vendors do not count
        $this->bill(['bill_no' => 'X', 'status' => 'cancelled', 'amount' => 99999]);

        $r = $this->actingAs($this->owner)->get(route('core.vendors.ledger', $this->vendor))->assertOk()->viewData('page')['props']['ledger'];

        $this->assertSame(['bill', 'bill', 'payment', 'payment', 'direct'], array_column($r['entries'], 'type'));
        $this->assertSame(['10000.00', '15000.00', '11000.00', '10000.00', '10000.00'], array_column($r['entries'], 'balance'));
        $this->assertSame('700.00', $r['entries'][4]['direct']);
        $this->assertSame('15000.00', $r['totals']['billed']);
        $this->assertSame('5000.00', $r['totals']['paid']);
        $this->assertSame('10000.00', $r['totals']['balance']);
        $this->assertSame('4000.00', $r['totals']['overdue']);   // B-2 is past its due date and still owes 4000
        $this->assertSame('700.00', $r['totals']['direct']);
    }

    public function test_the_ledger_date_filter_starts_from_an_opening_balance(): void
    {
        $b1 = $this->bill(['bill_date' => '2027-01-02', 'amount' => 10000]);
        $this->pay($this->owner, $b1, 4000, ['date' => '2027-01-10']);
        $this->bill(['bill_no' => 'B-2', 'bill_date' => '2027-01-15', 'amount' => 3000, 'due_date' => null]);

        $r = $this->actingAs($this->owner)->get(route('core.vendors.ledger', [$this->vendor, 'from' => '2027-01-11', 'to' => '2027-01-31']))->viewData('page')['props']['ledger'];

        $this->assertSame('6000.00', $r['opening']);
        $this->assertCount(1, $r['entries']);
        $this->assertSame('9000.00', $r['entries'][0]['balance']);
        $this->assertSame('9000.00', $r['totals']['balance']);   // the totals are "today", not filtered
    }

    public function test_the_ledger_shows_only_what_the_user_may_see(): void
    {
        $this->bill(['amount' => 10000]);
        $this->bill(['building_id' => $this->b2->id, 'bill_no' => 'B2-1', 'amount' => 7000]);

        $mine = $this->actingAs($this->accountant)->get(route('core.vendors.ledger', $this->vendor))->viewData('page')['props']['ledger'];
        $this->assertSame('10000.00', $mine['totals']['balance']);

        $theirs = $this->actingAs($this->otherAccountant)->get(route('core.vendors.ledger', $this->vendor))->viewData('page')['props']['ledger'];
        $this->assertSame('7000.00', $theirs['totals']['balance']);

        $all = $this->actingAs($this->owner)->get(route('core.vendors.ledger', $this->vendor))->viewData('page')['props']['ledger'];
        $this->assertSame('17000.00', $all['totals']['balance']);
    }

    public function test_the_ledger_needs_the_vendor_permission(): void
    {
        $this->actingAs($this->manager)->get(route('core.vendors.ledger', $this->vendor))->assertForbidden();
    }

    public function test_an_empty_ledger(): void
    {
        $r = $this->actingAs($this->owner)->get(route('core.vendors.ledger', $this->vendor))->viewData('page')['props']['ledger'];

        $this->assertSame([], $r['entries']);
        $this->assertSame('0.00', $r['totals']['balance']);
    }
}
