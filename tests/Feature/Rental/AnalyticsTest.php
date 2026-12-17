<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ExpenseService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $b1;

    private Building $b2;

    private int $seq = 0;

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

    private function lease(Building $b, array $override = [], string $unitStatus = 'occupied', int $baseRent = 10000): Lease
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $n = ++$this->seq;
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => $unitStatus, 'base_rent' => $baseRent]);
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create($override + [
            'lease_no' => "AN-$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(8)->toDateString(), 'end_date' => today()->addYears(2)->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function pay(Lease $lease, int $amount, string $date, ?int $billId = null): void
    {
        app(PaymentService::class)->receive($lease->tenant, $lease->building_id, array_filter([
            'amount' => $amount, 'date' => $date, 'method' => 'cash', 'bill_id' => $billId,
        ]), $this->owner);
    }

    private function spend(Building $b, int $amount, string $date): void
    {
        app(ExpenseService::class)->create([
            'building_id' => $b->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->firstOrFail()->id,
            'date' => $date, 'amount' => $amount, 'payment_method' => 'cash',
        ], $this->owner);
    }

    /** @return array<string, mixed> */
    private function data(User $user, array $query = []): array
    {
        return $this->actingAs($user)->get(route('rental.analytics.index', $query))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Rental/Analytics/Index'))->inertiaProps()['data'];
    }

    public function test_income_and_cost_are_set_against_the_month_before(): void
    {
        $lease = $this->lease($this->b1);
        $lastMonth = today()->startOfMonth()->subMonth();

        $this->pay($lease, 4000, today()->toDateString());
        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 1000, 'date' => today()->toDateString()]);
        $this->spend($this->b1, 1500, today()->toDateString());

        $this->pay($lease, 2000, $lastMonth->copy()->addDays(14)->toDateString());
        $this->spend($this->b1, 500, $lastMonth->copy()->addDays(9)->toDateString());

        $d = $this->data($this->owner);

        $this->assertSame('5000.00', $d['kpi']['income']['value']);
        $this->assertEquals(150.0, $d['kpi']['income']['change']);
        $this->assertSame('1500.00', $d['kpi']['expense']['value']);
        $this->assertEquals(200.0, $d['kpi']['expense']['change']);
        $this->assertSame('3500.00', $d['kpi']['net']['value']);
        $this->assertEquals(133.3, $d['kpi']['net']['change']);
        $this->assertEquals(30.0, $d['kpi']['expense_ratio']);

        $this->assertCount(12, $d['trend']);
        $this->assertSame(today()->format('Y-m'), end($d['trend'])['month']);
        $this->assertSame('5000.00', end($d['trend'])['income']);
        $this->assertSame('2000.00', $d['trend'][10]['income']);
        $this->assertSame('500.00', $d['trend'][10]['expense']);
        $this->assertSame(today()->startOfMonth()->subMonths(11)->format('Y-m'), $d['trend'][0]['month']);
    }

    public function test_a_month_with_nothing_before_it_has_no_percent_change(): void
    {
        $this->lease($this->b1);
        $this->pay(Lease::firstOrFail(), 1000, today()->toDateString());

        $this->assertNull($this->data($this->owner)['kpi']['income']['change']);
    }

    public function test_the_forecast_follows_the_leases_that_still_run(): void
    {
        $this->lease($this->b1, ['end_date' => today()->startOfMonth()->addMonth()->endOfMonth()->toDateString()]);   // ends next month
        $this->lease($this->b1);
        $this->lease($this->b1, ['start_date' => today()->startOfMonth()->addMonths(3)->toDateString(), 'end_date' => today()->addYears(2)->toDateString()]);   // starts in three months
        $this->lease($this->b2, ['status' => 'terminated']);   // never counts

        $f = $this->data($this->owner)['forecast'];

        $this->assertCount(3, $f['rows']);
        $this->assertSame(today()->startOfMonth()->addMonth()->format('Y-m'), $f['rows'][0]['month']);
        $this->assertSame([2, 1, 2], array_column($f['rows'], 'leases'));
        $this->assertSame(['20000.00', '10000.00', '20000.00'], array_column($f['rows'], 'contract'));
        // nothing has been billed yet: everything is expected to come in, and there is no usual cost
        $this->assertEquals(100.0, $f['efficiency']);
        $this->assertFalse($f['basis']['has_history']);
        $this->assertSame('0.00', $f['rows'][0]['expense']);
        $this->assertSame('20000.00', $f['rows'][0]['net']);
    }

    public function test_the_forecast_uses_the_share_really_collected_and_the_usual_cost(): void
    {
        $lease = $this->lease($this->b1);
        $last = today()->startOfMonth()->subMonth();

        $billing = app(BillingService::class);
        $bill = $billing->issue($billing->generateForLease($lease, $last->format('Y-m'), $this->owner));
        $this->pay($lease, 5000, today()->toDateString(), $bill->id);

        $this->spend($this->b1, 3000, $last->copy()->addDays(3)->toDateString());   // three finished months -> 1000 a month

        $f = $this->data($this->owner)['forecast'];

        $this->assertEquals(50.0, $f['efficiency']);
        $this->assertTrue($f['basis']['has_history']);
        $this->assertSame('5000.00', $f['rows'][0]['income']);
        $this->assertSame('1000.00', $f['rows'][0]['expense']);
        $this->assertSame('4000.00', $f['rows'][0]['net']);
        $this->assertEquals(50.0, $this->data($this->owner)['kpi']['efficiency']);
    }

    public function test_vacancy_loss_and_how_long_units_have_been_empty(): void
    {
        $this->lease($this->b1);
        $old = $this->lease($this->b1, ['status' => 'expired', 'end_date' => today()->subDays(30)->toDateString()], 'vacant', 8000);
        $this->lease($this->b2, ['status' => 'expired', 'end_date' => today()->subDays(5)->toDateString()], 'vacant', 12000);
        $this->lease($this->b2, [], 'owner_occupied');

        $d = $this->data($this->owner);

        $this->assertSame('20000.00', $d['kpi']['vacancy_loss']);
        $this->assertSame(2, $d['kpi']['vacant_units']);
        $this->assertSame([12000.0, 8000.0], array_map(fn ($r) => (float) $r['rent'], $d['vacancy']));   // biggest loss first
        $this->assertSame($old->unit->unit_no, $d['vacancy'][1]['unit_no']);
        $this->assertSame(30, $d['vacancy'][1]['days']);
        $this->assertSame(5, $d['vacancy'][0]['days']);
        // 4 units, one is the owner's own: 1 of 3 rentable is let
        $this->assertEquals(33.3, $d['kpi']['occupancy']);
    }

    public function test_buildings_are_compared_side_by_side(): void
    {
        $a = $this->lease($this->b1);
        $this->lease($this->b1, [], 'vacant');
        $b = $this->lease($this->b2);

        $this->pay($a, 6000, today()->toDateString());
        $this->pay($b, 2000, today()->toDateString());
        $this->spend($this->b1, 1000, today()->toDateString());
        $this->spend($this->b2, 1500, today()->toDateString());

        $rows = collect($this->data($this->owner)['compare'])->keyBy('name');

        $this->assertSame('6000.00', $rows['B1']['income']);
        $this->assertSame('5000.00', $rows['B1']['net']);
        $this->assertEquals(50.0, $rows['B1']['occupancy']);
        $this->assertSame('10000.00', $rows['B1']['vacancy_loss']);
        $this->assertSame('6000.00', $rows['B1']['income_per_unit']);
        $this->assertSame('500.00', $rows['B1']['cost_per_unit']);
        $this->assertSame('500.00', $rows['B2']['net']);
        $this->assertEquals(100.0, $rows['B2']['occupancy']);
    }

    public function test_one_building_can_be_picked(): void
    {
        $this->pay($this->lease($this->b1), 6000, today()->toDateString());
        $this->pay($this->lease($this->b2), 2000, today()->toDateString());

        $d = $this->data($this->owner, ['building_id' => $this->b2->id]);

        $this->assertSame('2000.00', $d['kpi']['income']['value']);
        $this->assertCount(1, $d['compare']);
    }

    public function test_people_see_only_their_buildings_and_only_with_the_permission(): void
    {
        $this->pay($this->lease($this->b1), 6000, today()->toDateString());
        $this->pay($this->lease($this->b2), 2000, today()->toDateString());

        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $manager->buildings()->attach($this->b1->id);

        $d = $this->data($manager);
        $this->assertSame('6000.00', $d['kpi']['income']['value']);
        $this->assertCount(1, $d['compare']);

        $this->actingAs($manager)->get(route('rental.analytics.index', ['building_id' => $this->b2->id]))->assertForbidden();

        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->b1->id);
        $this->actingAs($caretaker)->get(route('rental.analytics.index'))->assertForbidden();

        $this->get('/logout');
        auth()->logout();
        $this->get(route('rental.analytics.index'))->assertRedirect();
    }

    public function test_head_office_costs_count_for_the_owner_only(): void
    {
        $this->lease($this->b1);
        app(ExpenseService::class)->create([
            'building_id' => null, 'category_id' => ExpenseCategory::where('name', 'Office / Admin')->firstOrFail()->id,
            'date' => today()->toDateString(), 'amount' => 700, 'payment_method' => 'cash',
        ], $this->owner);

        $this->assertSame('700.00', $this->data($this->owner)['kpi']['expense']['value']);
        $this->assertSame('0.00', $this->data($this->owner, ['building_id' => $this->b1->id])['kpi']['expense']['value']);
    }
}
