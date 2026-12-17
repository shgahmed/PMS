<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Cheque;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ChequeService;
use Modules\Core\Services\LedgerReportService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class ChequeTest extends TestCase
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

    private function service(): ChequeService
    {
        return app(ChequeService::class);
    }

    private function rentBill(): array
    {
        $floor = Floor::create(['building_id' => $this->b1->id, 'level_no' => 1, 'name' => '1st']);
        $unit = Unit::create(['building_id' => $this->b1->id, 'floor_id' => $floor->id, 'unit_no' => 'A1', 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => 'Karim', 'phone' => '01712345678', 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => 'LS-1', 'building_id' => $this->b1->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2027-12-31', 'rent' => 10000, 'service_charge' => 0, 'due_day' => 5, 'grace_days' => 3, 'status' => 'active',
        ]);
        $s = app(BillingService::class);

        return [$tenant, $s->issue($s->generateForLease($lease, '2026-03', $this->owner))];
    }

    private function chequeData(array $o = []): array
    {
        return array_merge(['direction' => 'issued', 'cheque_no' => '000123', 'bank_name' => 'City', 'party_name' => 'Otis Lift', 'amount' => 5000, 'cheque_date' => today()->toDateString(), 'building_id' => $this->b1->id], $o);
    }

    public function test_a_cheque_receipt_goes_into_the_register(): void
    {
        [$tenant, $bill] = $this->rentBill();
        $payment = app(PaymentService::class)->receive($tenant, $this->b1->id, ['amount' => 10000, 'date' => today()->toDateString(), 'method' => 'cheque', 'ref_no' => 'CH-77'], $this->owner);
        app(PaymentService::class)->receive($tenant, $this->b1->id, ['amount' => 1, 'date' => today()->toDateString(), 'method' => 'cash'], $this->owner);

        $this->assertSame(1, Cheque::count());
        $c = Cheque::firstOrFail();
        $this->assertSame('received', $c->direction);
        $this->assertSame('CH-77', $c->cheque_no);
        $this->assertSame('Karim', $c->party_name);
        $this->assertSame('10000.00', $c->amount);
        $this->assertSame('pending', $c->status);
        $this->assertSame($payment->id, $c->source_id);
        $this->assertSame($this->b1->id, $c->building_id);
    }

    public function test_a_received_cheque_goes_pending_deposited_cleared_in_that_order(): void
    {
        $c = $this->service()->create($this->chequeData(['direction' => 'received']), $this->owner);

        try {
            $this->service()->clear($c, today()->toDateString());
            $this->fail('cleared without being deposited');
        } catch (ValidationException) {
        }

        $this->service()->deposit($c, null, today()->toDateString());
        $this->assertSame('deposited', $c->fresh()->status);
        $this->service()->clear($c, today()->toDateString());
        $this->assertSame('cleared', $c->fresh()->status);

        $this->expectException(ValidationException::class);
        $this->service()->bounce($c, today()->toDateString(), null, $this->owner);   // finished is finished
    }

    public function test_an_issued_cheque_clears_without_a_deposit_and_cannot_be_deposited(): void
    {
        $c = $this->service()->create($this->chequeData(), $this->owner);

        try {
            $this->service()->deposit($c, null, today()->toDateString());
            $this->fail('an issued cheque was deposited');
        } catch (ValidationException) {
        }

        $this->service()->clear($c, today()->toDateString());
        $this->assertSame('cleared', $c->fresh()->status);
    }

    public function test_cancel_only_while_in_hand_and_dates_cannot_be_in_the_future(): void
    {
        $c = $this->service()->create($this->chequeData(['direction' => 'received']), $this->owner);

        try {
            $this->service()->deposit($c, null, today()->addDay()->toDateString());
            $this->fail('future date accepted');
        } catch (ValidationException) {
        }

        $this->service()->deposit($c, null, today()->toDateString());
        $this->expectException(ValidationException::class);
        $this->service()->cancel($c, 'oops');
    }

    public function test_a_bounced_rent_cheque_takes_the_receipt_back(): void
    {
        [$tenant, $bill] = $this->rentBill();
        $payment = app(PaymentService::class)->receive($tenant, $this->b1->id, ['amount' => 10000, 'date' => today()->toDateString(), 'method' => 'cheque', 'ref_no' => 'CH-9'], $this->owner);
        $this->assertSame('paid', $bill->fresh()->status);
        $cheque = Cheque::firstOrFail();

        $this->service()->deposit($cheque, null, today()->toDateString());
        $this->service()->bounce($cheque, today()->toDateString(), 'insufficient funds', $this->owner);

        $this->assertSame('bounced', $cheque->fresh()->status);
        $this->assertStringContainsString('insufficient funds', $cheque->fresh()->note);
        $this->assertSame('reversed', $payment->fresh()->status);
        $this->assertStringContainsString('Cheque bounced', $payment->fresh()->reversed_reason);
        $this->assertSame('issued', $bill->fresh()->status);
        $this->assertSame('10000.00', $bill->fresh()->balance);

        // the books follow: money back out of the bank, rent receivable again
        $this->assertSame(0, app(LedgerReportService::class)->balanceOf('bank'));
        $this->assertSame(1000000, app(LedgerReportService::class)->balanceOf('ar'));
    }

    public function test_a_failed_reversal_undoes_the_bounce(): void
    {
        [$tenant] = $this->rentBill();
        $payment = app(PaymentService::class)->receive($tenant, $this->b1->id, ['amount' => 10000, 'date' => today()->toDateString(), 'method' => 'cheque'], $this->owner);
        $cheque = Cheque::firstOrFail();

        // reversing the receipt by hand cancels the cheque that was still on its way; bouncing it afterwards is refused
        app(PaymentService::class)->reverse($payment, 'entered twice', $this->owner);
        $this->assertSame('cancelled', $cheque->fresh()->status);

        $this->expectException(ValidationException::class);
        $this->service()->bounce($cheque, today()->toDateString(), null, $this->owner);
    }

    public function test_a_bounced_issued_cheque_only_changes_the_register(): void
    {
        $c = $this->service()->create($this->chequeData(), $this->owner);
        $this->service()->bounce($c, today()->toDateString(), 'signature', $this->owner);

        $this->assertSame('bounced', $c->fresh()->status);
        $this->assertSame(0, Payment::count());
    }

    public function test_edit_only_while_nothing_has_happened_and_linked_ones_keep_their_amount(): void
    {
        $c = $this->service()->create($this->chequeData(['direction' => 'received']), $this->owner);
        $this->service()->update($c, ['party_name' => 'Rahim', 'amount' => 6000, 'direction' => 'received', 'cheque_date' => today()->toDateString()]);
        $this->assertSame('6000.00', $c->fresh()->amount);

        $linked = Cheque::create(['direction' => 'received', 'party_name' => 'T', 'amount' => 100, 'cheque_date' => today(), 'source_type' => 'rental_payment', 'source_id' => 1]);
        $this->service()->update($linked, ['amount' => 999, 'party_name' => 'Other', 'cheque_no' => 'X1', 'cheque_date' => today()->toDateString()]);
        $this->assertSame('100.00', $linked->fresh()->amount);
        $this->assertSame('T', $linked->fresh()->party_name);
        $this->assertSame('X1', $linked->fresh()->cheque_no);

        $this->service()->deposit($c, null, today()->toDateString());
        $this->expectException(ValidationException::class);
        $this->service()->update($c, ['party_name' => 'Late']);
    }

    public function test_pages_filters_and_permissions(): void
    {
        $this->service()->create($this->chequeData(['party_name' => 'Due One', 'cheque_date' => today()->subDay()->toDateString()]), $this->owner);
        $this->service()->create($this->chequeData(['party_name' => 'Future', 'cheque_date' => today()->addDays(10)->toDateString()]), $this->owner);
        $this->service()->create($this->chequeData(['party_name' => 'Other building', 'building_id' => $this->b2->id]), $this->owner);

        $this->actingAs($this->owner)->get('/accounting/cheques')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Cheques/Index')->where('totals.due', 2)->where('totals.to_clear', '15000.00')->has('cheques.data', 3));
        $this->actingAs($this->owner)->get('/accounting/cheques?status=due')->assertOk()->assertInertia(fn ($p) => $p->has('cheques.data', 2));
        $this->actingAs($this->owner)->get('/accounting/cheques?search=Future')->assertOk()->assertInertia(fn ($p) => $p->has('cheques.data', 1)->where('cheques.data.0.post_dated', true));

        $acct = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $acct->buildings()->attach($this->b1->id);
        $this->actingAs($acct)->get('/accounting/cheques')->assertOk()->assertInertia(fn ($p) => $p->has('cheques.data', 2));

        $other = Cheque::where('party_name', 'Other building')->firstOrFail();
        $this->actingAs($acct)->post("/accounting/cheques/{$other->id}/clear", ['date' => today()->toDateString()])->assertForbidden();

        $care = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $care->buildings()->attach($this->b1->id);
        $this->actingAs($care)->get('/accounting/cheques')->assertForbidden();
    }

    public function test_http_actions(): void
    {
        $this->actingAs($this->owner)->post('/accounting/cheques', $this->chequeData(['direction' => 'received', 'amount' => 0]))->assertSessionHasErrors('amount');
        $this->actingAs($this->owner)->post('/accounting/cheques', $this->chequeData(['direction' => 'received']))->assertRedirect();

        $c = Cheque::firstOrFail();
        $this->actingAs($this->owner)->post("/accounting/cheques/{$c->id}/clear", ['date' => today()->toDateString()])->assertSessionHasErrors('status');
        $this->actingAs($this->owner)->post("/accounting/cheques/{$c->id}/deposit", ['date' => today()->toDateString()])->assertRedirect();
        $this->actingAs($this->owner)->post("/accounting/cheques/{$c->id}/clear", ['date' => today()->toDateString()])->assertRedirect();
        $this->assertSame('cleared', $c->fresh()->status);
    }
}
