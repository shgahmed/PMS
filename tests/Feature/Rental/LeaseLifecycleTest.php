<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Settlement;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\LeaseService;
use Modules\Rental\Services\PaymentService;
use Modules\Rental\Services\SettlementService;
use Tests\TestCase;

class LeaseLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private User $otherManager;

    private Building $b1;

    private Building $b2;

    private int $seq = 0;

    private LeaseService $leases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->caretaker = $this->staff('caretaker', $this->b1);
        $this->otherManager = $this->staff('building_manager', $this->b2);
        $this->leases = app(LeaseService::class);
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

    private function lease(?Building $b = null, array $over = [], ?Tenant $tenant = null): Lease
    {
        $b ??= $this->b1;
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
        $tenant ??= Tenant::create(['name' => "Tenant $n", 'phone' => '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create($over + [
            'lease_no' => "LS-T$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(6)->startOfMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function deposit(Lease $l, float $amount): void
    {
        $this->leases->recordDeposit($l, ['type' => 'received', 'amount' => $amount, 'date' => today()->subMonths(6)->toDateString()], $this->owner);
    }

    private function issueBill(Lease $l, string $month): Bill
    {
        $svc = app(BillingService::class);

        return $svc->issue($svc->generateForLease($l, $month, $this->owner));
    }

    private function settle(Lease $l, array $over = []): Settlement
    {
        return app(SettlementService::class)->settle($l, $over + ['move_out_on' => today()->toDateString()], $this->owner);
    }

    // ---- rent history -----------------------------------------------------------------------

    public function test_a_rent_change_is_read_back_by_date_and_used_for_new_bills(): void
    {
        $lease = $this->lease(null, ['start_date' => '2026-01-01']);

        $this->leases->changeRent($lease, 12000, '2026-04-01', 'Market rate', $this->owner);

        $lease->refresh();
        $this->assertSame('10000.00', $lease->rentOn(new \DateTime('2026-03-31')));
        $this->assertSame('12000.00', $lease->rentOn(new \DateTime('2026-04-01')));
        $this->assertSame('10000.00', $lease->rentOn(new \DateTime('2025-01-01')));   // before the lease: the first old rent

        $march = app(BillingService::class)->generateForLease($lease, '2026-03', $this->owner);
        $april = app(BillingService::class)->generateForLease($lease, '2026-04', $this->owner);
        $this->assertEquals(10000, $march->items()->where('kind', 'rent')->value('amount'));
        $this->assertEquals(12000, $april->items()->where('kind', 'rent')->value('amount'));
    }

    public function test_a_future_dated_change_waits_until_its_day(): void
    {
        $lease = $this->lease();
        $this->leases->changeRent($lease, 15000, today()->addDays(10)->toDateString(), null, $this->owner);
        $this->assertEquals(10000, $lease->fresh()->rent);

        $this->leases->applyIncrements(today()->addDays(10));
        $this->assertEquals(15000, $lease->fresh()->rent);
    }

    public function test_changing_the_rent_twice_on_one_day_keeps_the_last(): void
    {
        $lease = $this->lease();
        $this->leases->changeRent($lease, 11000, today()->toDateString(), null, $this->owner);
        $this->leases->changeRent($lease, 11500, today()->toDateString(), null, $this->owner);

        $this->assertSame(1, $lease->rentChanges()->count());
        $this->assertEquals(11500, $lease->fresh()->rent);
        $this->assertEquals(10000, $lease->rentChanges()->first()->old_rent);
    }

    public function test_rent_form_checks_access_and_dates(): void
    {
        $lease = $this->lease();
        $payload = ['new_rent' => 12000, 'effective_on' => today()->toDateString()];

        $this->actingAs($this->manager)->post("/rental/leases/{$lease->id}/rent", $payload)->assertSessionHasNoErrors();
        $this->assertEquals(12000, $lease->fresh()->rent);

        $this->actingAs($this->otherManager)->post("/rental/leases/{$lease->id}/rent", $payload)->assertForbidden();
        $this->actingAs($this->caretaker)->post("/rental/leases/{$lease->id}/rent", $payload)->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/leases/{$lease->id}/rent", ['effective_on' => '2000-01-01'] + $payload)->assertSessionHasErrors('effective_on');
    }

    public function test_non_money_terms_can_be_corrected_on_active_and_draft(): void
    {
        $lease = $this->lease(null, ['due_day' => 5, 'grace_days' => 0]);
        $payload = ['due_day' => 10, 'grace_days' => 7, 'late_fee_type' => 'flat', 'late_fee_value' => 250, 'doc_url' => 'https://example.com/lease.pdf'];

        $this->actingAs($this->manager)->put("/rental/leases/{$lease->id}/terms", $payload)->assertSessionHasNoErrors();
        $lease->refresh();
        $this->assertSame(10, $lease->due_day);
        $this->assertSame(7, $lease->grace_days);
        $this->assertEquals('flat', $lease->late_fee_rule['type']);
        $this->assertEquals(250, $lease->late_fee_rule['value']);
        $this->assertSame('https://example.com/lease.pdf', $lease->doc_url);

        $this->actingAs($this->manager)->put("/rental/leases/{$lease->id}/terms", ['due_day' => 0, 'grace_days' => 7])->assertSessionHasErrors('due_day');
        $this->actingAs($this->manager)->put("/rental/leases/{$lease->id}/terms", ['due_day' => 10, 'grace_days' => 99])->assertSessionHasErrors('grace_days');
        $this->actingAs($this->caretaker)->put("/rental/leases/{$lease->id}/terms", $payload)->assertForbidden();

        $draft = $this->lease(null, ['status' => 'draft', 'end_date' => today()->addMonths(6)->toDateString()]);
        $newEnd = today()->addYear()->toDateString();
        $this->actingAs($this->manager)->put("/rental/leases/{$draft->id}/terms", [
            'due_day' => 8, 'grace_days' => 2, 'end_date' => $newEnd,
        ])->assertSessionHasNoErrors();
        $this->assertSame($newEnd, $draft->fresh()->end_date->toDateString());

        $ended = $this->lease(null, ['status' => 'terminated']);
        $this->actingAs($this->manager)->put("/rental/leases/{$ended->id}/terms", ['due_day' => 12, 'grace_days' => 1])->assertSessionHasErrors('status');
    }

    // ---- yearly increment -------------------------------------------------------------------

    public function test_the_daily_job_applies_every_missed_increment(): void
    {
        $lease = $this->lease(null, ['increment_pct' => 10, 'increment_cycle_months' => 12, 'next_increment_date' => today()->subMonths(13)->toDateString(), 'start_date' => today()->subMonths(26)->toDateString(), 'end_date' => today()->addYear()->toDateString()]);

        $this->assertSame(2, $this->leases->applyIncrements());

        $lease->refresh();
        $this->assertEquals(12100, $lease->rent);   // 10000 -> 11000 -> 12100
        $this->assertSame(['increment', 'increment'], $lease->rentChanges()->orderBy('effective_on')->pluck('kind')->all());
        $this->assertSame(today()->addMonths(11)->toDateString(), $lease->next_increment_date->toDateString());

        $this->assertSame(0, $this->leases->applyIncrements());   // nothing more today
    }

    public function test_increments_skip_leases_that_should_not_get_one(): void
    {
        $zero = $this->lease(null, ['increment_pct' => 0, 'next_increment_date' => today()->subDay()->toDateString()]);
        $draft = $this->lease(null, ['status' => 'draft', 'increment_pct' => 10, 'next_increment_date' => today()->subDay()->toDateString()]);
        $ended = $this->lease(null, ['increment_pct' => 10, 'next_increment_date' => today()->addDay()->toDateString(), 'end_date' => today()->addDays(5)->toDateString()]);
        $afterEnd = $this->lease(null, ['increment_pct' => 10, 'next_increment_date' => today()->subDay()->toDateString(), 'end_date' => today()->subDays(3)->toDateString(), 'status' => 'expired']);

        $this->assertSame(0, $this->leases->applyIncrements());
        foreach ([$zero, $draft, $ended, $afterEnd] as $l) {
            $this->assertEquals(10000, $l->fresh()->rent);
        }
    }

    public function test_the_artisan_command_runs_the_job(): void
    {
        $lease = $this->lease(null, ['increment_pct' => 5, 'next_increment_date' => today()->toDateString()]);

        Artisan::call('rental:apply-increments');

        $this->assertEquals(10500, $lease->fresh()->rent);
    }

    // ---- notice and renewals board ----------------------------------------------------------

    public function test_notice_is_recorded_and_can_be_removed(): void
    {
        $lease = $this->lease();
        $out = today()->addDays(30)->toDateString();

        $this->actingAs($this->manager)->post("/rental/leases/{$lease->id}/notice", ['given_on' => today()->toDateString(), 'move_out_on' => $out, 'note' => 'Moving to Chittagong'])->assertSessionHasNoErrors();
        $this->assertSame($out, $lease->fresh()->planned_move_out->toDateString());

        $this->actingAs($this->manager)->post("/rental/leases/{$lease->id}/notice", ['given_on' => today()->toDateString(), 'move_out_on' => today()->subDay()->toDateString()])->assertSessionHasErrors('move_out_on');

        $this->actingAs($this->manager)->delete("/rental/leases/{$lease->id}/notice");
        $this->assertNull($lease->fresh()->planned_move_out);

        $this->actingAs($this->caretaker)->post("/rental/leases/{$lease->id}/notice", ['given_on' => today()->toDateString(), 'move_out_on' => $out])->assertForbidden();
    }

    public function test_the_renewals_board_lists_what_is_running_out(): void
    {
        $soon = $this->lease(null, ['end_date' => today()->addDays(20)->toDateString(), 'increment_pct' => 10]);
        $later = $this->lease(null, ['end_date' => today()->addDays(80)->toDateString()]);
        $far = $this->lease(null, ['end_date' => today()->addDays(200)->toDateString()]);
        $over = $this->lease(null, ['end_date' => today()->subDays(5)->toDateString(), 'status' => 'expired']);
        $leaving = $this->lease(null, ['planned_move_out' => today()->addDays(10)->toDateString(), 'notice_given_on' => today()->toDateString()]);
        $gone = $this->lease(null, ['end_date' => today()->addDays(5)->toDateString(), 'status' => 'terminated']);
        $foreign = $this->lease($this->b2, ['end_date' => today()->addDays(5)->toDateString()]);

        $rows = collect($this->actingAs($this->manager)->get('/rental/leases/renewals')->assertOk()->viewData('page')['props']['rows']);

        $this->assertSame([$over->id, $soon->id, $later->id, $leaving->id], $rows->pluck('id')->all());   // by end date; the one leaving ends a year away
        $this->assertNotContains($far->id, $rows->pluck('id')->all());
        $this->assertNotContains($gone->id, $rows->pluck('id')->all());
        $this->assertNotContains($foreign->id, $rows->pluck('id')->all());
        $this->assertSame(11000.0, (float) $rows->firstWhere('id', $soon->id)['suggested_rent']);
        $this->assertLessThan(0, $rows->firstWhere('id', $over->id)['days_left']);

        $wide = collect($this->actingAs($this->manager)->get('/rental/leases/renewals?days=180')->viewData('page')['props']['rows'])->pluck('id');
        $this->assertNotContains($far->id, $wide->all());   // 200 days is still beyond
    }

    // ---- move-out settlement ----------------------------------------------------------------

    private function dayShare(): array
    {
        return [(int) today()->day, (int) today()->daysInMonth];
    }

    public function test_settlement_uses_the_deposit_for_dues_then_deductions_then_refunds_the_rest(): void
    {
        $lease = $this->lease();
        $this->deposit($lease, 40000);
        $lastMonth = $this->issueBill($lease, today()->subMonth()->format('Y-m'));   // 10,000 unpaid

        $s = $this->settle($lease, ['lines' => [['kind' => 'damage', 'description' => 'Broken door', 'amount' => 5000]], 'refund_method' => 'bank']);

        [$d, $dim] = $this->dayShare();
        $finalRent = round(10000 * $d / $dim, 2);
        $dues = round(10000 + $finalRent, 2);

        $this->assertEquals(40000, $s->deposit_held);
        $this->assertEqualsWithDelta($dues, (float) $s->dues_total, 0.001);
        $this->assertEqualsWithDelta($dues, (float) $s->dues_paid_from_deposit, 0.001);
        $this->assertEquals(0, $s->dues_left);
        $this->assertEquals(5000, $s->deductions_from_deposit);
        $this->assertEquals(0, $s->shortfall);
        $this->assertEqualsWithDelta(40000 - $dues - 5000, (float) $s->refund, 0.001);
        $this->assertSame('bank', $s->refund_method);

        $lease->refresh();
        $this->assertSame('terminated', $lease->status);
        $this->assertSame(0, $lease->depositBalanceCents());
        $this->assertSame('vacant', $lease->unit->fresh()->status);
        $this->assertSame('paid', $lastMonth->fresh()->status);
        $this->assertSame(0, Bill::whereIn('status', Bill::OPEN)->where('balance', '>', 0)->count());
        $this->assertSame(['adjusted', 'forfeited', 'refunded'], $lease->deposits()->where('type', '!=', 'received')->orderBy('id')->pluck('type')->all());

        $payment = Payment::firstOrFail();
        $this->assertSame('deposit', $payment->method);
        $this->assertEqualsWithDelta($dues, (float) $payment->amount, 0.001);
    }

    public function test_when_the_deposit_is_too_small_the_dues_stay_open_and_nothing_is_refunded(): void
    {
        $lease = $this->lease();
        $this->deposit($lease, 6000);
        $old = $this->issueBill($lease, today()->subMonths(2)->format('Y-m'));
        $this->issueBill($lease, today()->subMonth()->format('Y-m'));

        $s = $this->settle($lease, ['lines' => [['description' => 'Cleaning', 'amount' => 1000]]]);

        $this->assertEquals(6000, $s->dues_paid_from_deposit);
        $this->assertGreaterThan(0, (float) $s->dues_left);
        $this->assertEquals(0, $s->deductions_from_deposit);
        $this->assertEquals(1000, $s->shortfall);
        $this->assertEquals(0, $s->refund);
        $this->assertSame('partial', $old->fresh()->status);     // oldest bill is paid first
        $this->assertSame(0, $lease->fresh()->depositBalanceCents());
    }

    public function test_deductions_beyond_what_is_left_become_a_shortfall(): void
    {
        $lease = $this->lease();
        $this->deposit($lease, 20000);

        $s = $this->settle($lease, ['bill_final_month' => false, 'lines' => [['description' => 'Repainting', 'amount' => 15000], ['description' => 'Door', 'amount' => 9000]]]);

        $this->assertEquals(24000, $s->deductions_total);
        $this->assertEquals(20000, $s->deductions_from_deposit);
        $this->assertEquals(4000, $s->shortfall);
        $this->assertEquals(0, $s->refund);
        $this->assertCount(2, $s->lines);
    }

    public function test_no_deposit_no_problem(): void
    {
        $lease = $this->lease();

        $s = $this->settle($lease, ['bill_final_month' => false]);

        $this->assertEquals(0, $s->deposit_held);
        $this->assertEquals(0, $s->refund);
        $this->assertSame('terminated', $lease->fresh()->status);
    }

    public function test_the_deposit_is_only_used_for_this_tenancy(): void
    {
        $tenant = Tenant::create(['name' => 'Two flats', 'phone' => '01700099999', 'type' => 'family']);
        $leaving = $this->lease(null, [], $tenant);
        $staying = $this->lease(null, [], $tenant);
        $this->deposit($leaving, 50000);
        $theirs = $this->issueBill($staying, today()->subMonth()->format('Y-m'));

        $s = $this->settle($leaving, ['bill_final_month' => false]);

        $this->assertEquals(0, $s->dues_total);
        $this->assertSame('issued', $theirs->fresh()->status);   // the other flat's bill is untouched
        $this->assertEquals(50000, $s->refund);
    }

    public function test_unpaid_bills_of_the_previous_lease_in_the_chain_count(): void
    {
        $parent = $this->lease(null, ['start_date' => today()->subMonths(14)->startOfMonth()->toDateString(), 'end_date' => today()->subMonths(2)->endOfMonth()->toDateString()]);
        $this->deposit($parent, 30000);
        $oldBill = $this->issueBill($parent, today()->subMonths(10)->format('Y-m'));

        $child = $this->leases->create([
            'start_date' => today()->subMonths(1)->startOfMonth()->toDateString(), 'end_date' => today()->addMonths(11)->toDateString(),
            'rent' => 11000, 'service_charge' => 0, 'advance_amount' => 0, 'increment_pct' => 0, 'increment_cycle_months' => 12,
            'due_day' => 5, 'grace_days' => 0, 'notice_period_days' => 30, 'status' => 'active',
        ], $this->owner, $parent);

        $this->assertSame(30000, $child->depositBalanceCents() / 100);   // deposit travelled with the tenant

        $s = $this->settle($child, ['bill_final_month' => false]);

        $this->assertEquals(10000, $s->dues_total);
        $this->assertSame('paid', $oldBill->fresh()->status);
        $this->assertEquals(20000, $s->refund);
    }

    public function test_a_lease_can_only_be_settled_once_and_not_while_in_draft(): void
    {
        $lease = $this->lease();
        $this->settle($lease, ['bill_final_month' => false]);

        try {
            $this->settle($lease->fresh(), ['bill_final_month' => false]);
            $this->fail('twice');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->expectException(ValidationException::class);
        $this->settle($this->lease(null, ['status' => 'draft']), ['bill_final_month' => false]);
    }

    public function test_a_failed_settlement_changes_nothing(): void
    {
        $lease = $this->lease();
        $this->deposit($lease, 1000);

        try {
            $this->settle($lease, ['lines' => [['description' => '', 'amount' => 100]]]);
            $this->fail('bad line');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame('occupied', $lease->unit->fresh()->status);
        $this->assertSame(0, Settlement::count());
    }

    public function test_settle_form_and_pages(): void
    {
        $lease = $this->lease();
        $this->deposit($lease, 10000);

        $page = $this->actingAs($this->manager)->get("/rental/leases/{$lease->id}/move-out")->assertOk()->viewData('page')['props'];
        $this->assertSame('10000.00', $page['preview']['deposit']);

        $this->actingAs($this->otherManager)->get("/rental/leases/{$lease->id}/move-out")->assertForbidden();
        $this->actingAs($this->caretaker)->get("/rental/leases/{$lease->id}/move-out")->assertForbidden();

        $this->actingAs($this->manager)->post("/rental/leases/{$lease->id}/settle", ['move_out_on' => today()->addDay()->toDateString()])->assertSessionHasErrors('move_out_on');
        $this->actingAs($this->manager)->post("/rental/leases/{$lease->id}/settle", ['move_out_on' => today()->toDateString(), 'bill_final_month' => false, 'lines' => [['kind' => 'damage', 'description' => 'Wall', 'amount' => 2000]]])
            ->assertSessionHasNoErrors()->assertRedirect(route('rental.leases.show', $lease));

        $this->assertEquals(8000, Settlement::firstOrFail()->refund);
        $this->actingAs($this->manager)->get("/rental/leases/{$lease->id}/move-out")->assertNotFound();

        $show = $this->actingAs($this->manager)->get("/rental/leases/{$lease->id}")->assertOk()->viewData('page')['props'];
        $this->assertSame(8000.0, $show['settlement']['refund']);
        $this->assertFalse($show['canSettle']);
    }
}
