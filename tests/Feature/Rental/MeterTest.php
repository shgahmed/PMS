<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\MeterReading;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Models\UtilityRate;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\UtilityService;
use Tests\TestCase;

class MeterTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private User $guard;

    private Building $b1;

    private Building $b2;

    private Unit $unit;

    private Lease $lease;

    private int $seq = 0;

    private string $month;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->month = now()->format('Y-m');

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', [$this->b1]);
        $this->caretaker = $this->staff('caretaker', [$this->b1]);
        $this->guard = $this->staff('guard', [$this->b1]);

        $this->unit = $this->unit($this->b1);
        $this->lease = $this->lease($this->unit);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, array $buildings): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach(collect($buildings)->pluck('id'));

        return $u;
    }

    private function unit(Building $b): Unit
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $n = ++$this->seq;

        return Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
    }

    private function lease(Unit $unit): Lease
    {
        $n = ++$this->seq;
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create([
            'lease_no' => "LS-$n", 'building_id' => $unit->building_id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(6)->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function meter(array $o = []): Meter
    {
        return Meter::create($o + [
            'building_id' => $this->b1->id, 'unit_id' => $this->unit->id, 'type' => 'electricity', 'meter_no' => 'M'.(++$this->seq),
            'is_main' => false, 'is_billable' => true, 'multiplier' => 1, 'digits' => 5, 'initial_reading' => 1000, 'is_active' => true,
        ]);
    }

    private function flatRate(float $rate = 10, array $o = []): UtilityRate
    {
        return UtilityRate::create($o + [
            'building_id' => null, 'type' => 'electricity', 'mode' => 'flat', 'rate' => $rate, 'service_charge' => 0, 'min_charge' => 0,
            'vat_pct' => 0, 'effective_from' => '2020-01-01', 'is_active' => true,
        ]);
    }

    private function svc(): UtilityService
    {
        return app(UtilityService::class);
    }

    private function read(Meter $m, string $month, float $value, array $o = [], ?User $by = null): MeterReading
    {
        return $this->svc()->recordReading($m, $month, $o + ['reading' => $value, 'reading_date' => today()->toDateString()], $by ?? $this->caretaker);
    }

    private function prev(int $n): string
    {
        return now()->subMonthsNoOverflow($n)->format('Y-m');
    }

    // ---- readings --------------------------------------------------------

    public function test_first_reading_starts_from_the_initial_reading_and_applies_the_multiplier(): void
    {
        $m = $this->meter(['multiplier' => 2]);
        $r = $this->read($m, $this->month, 1100);

        $this->assertSame('1000.000', $r->previous_reading);
        $this->assertSame('200.000', $r->consumption);   // (1100 - 1000) x 2
    }

    public function test_next_month_continues_from_the_last_reading(): void
    {
        $m = $this->meter();
        $this->read($m, $this->prev(1), 1100);
        $r = $this->read($m, $this->month, 1250);

        $this->assertSame('1100.000', $r->previous_reading);
        $this->assertSame('150.000', $r->consumption);
    }

    public function test_a_lower_reading_is_rejected_unless_the_meter_rolled_over_or_was_replaced(): void
    {
        $m = $this->meter(['initial_reading' => 99900]);

        try {
            $this->read($m, $this->month, 120);
            $this->fail('Should have been rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reading', $e->errors());
        }

        $rolled = $this->read($m, $this->month, 120, ['special' => 'rollover']);
        $this->assertSame('220.000', $rolled->consumption);   // 100000 - 99900 + 120

        $replaced = $this->read($this->meter(['initial_reading' => 5000]), $this->month, 40, ['special' => 'replaced']);
        $this->assertSame('40.000', $replaced->consumption);
    }

    public function test_reading_cannot_have_more_digits_than_the_meter(): void
    {
        $this->expectException(ValidationException::class);
        $this->read($this->meter(['digits' => 4, 'initial_reading' => 0]), $this->month, 10000);
    }

    public function test_a_month_can_be_corrected_until_it_is_billed_or_followed_by_another(): void
    {
        $m = $this->meter();
        $first = $this->read($m, $this->prev(1), 1100);
        $fixed = $this->read($m, $this->prev(1), 1120);   // same month again = correction
        $this->assertSame($first->id, $fixed->id);
        $this->assertSame('120.000', $fixed->consumption);
        $this->assertSame(1, MeterReading::count());

        $this->read($m, $this->month, 1300);
        $this->expectException(ValidationException::class);   // last month is closed now
        $this->read($m, $this->prev(1), 1110);
    }

    public function test_unusual_consumption_is_flagged(): void
    {
        $m = $this->meter(['initial_reading' => 0]);
        $this->read($m, $this->prev(3), 100);
        $this->read($m, $this->prev(2), 200);
        $this->read($m, $this->prev(1), 300);

        $this->assertNull($this->read($m, $this->month, 450)->flag);   // 150 vs 100 average: fine
        $this->assertSame('high', $this->read($m, $this->month, 600)->flag);   // 300 > 2 x 100
        $this->assertSame('zero', $this->read($m, $this->month, 300)->flag);

        // a brand new meter has nothing to compare with
        $this->assertNull($this->read($this->meter(['initial_reading' => 0]), $this->month, 900)->flag);
    }

    // ---- tariff ----------------------------------------------------------

    public function test_flat_tariff_with_service_minimum_and_vat(): void
    {
        $plain = $this->flatRate(10);
        $this->assertSame(100000, $this->svc()->cost($plain, 100));   // 100 units x 10 = 1000.00

        $plain->update(['service_charge' => 50, 'min_charge' => 300, 'vat_pct' => 5]);
        $this->assertSame((int) round((30000 + 5000) * 1.05), $this->svc()->cost($plain->fresh(), 10));   // minimum 300 applies: (300 + 50) + 5%
        $this->assertSame((int) round((100000 + 5000) * 1.05), $this->svc()->cost($plain->fresh(), 100));
    }

    public function test_slab_tariff(): void
    {
        $rate = $this->flatRate(0, ['mode' => 'slab', 'slabs' => [['up_to' => 75, 'rate' => 4], ['up_to' => 200, 'rate' => 6], ['up_to' => null, 'rate' => 10]]]);

        $this->assertSame(30000, $this->svc()->cost($rate, 75));     // 75 x 4
        $this->assertSame(66000, $this->svc()->cost($rate, 135));    // 75 x 4 + 60 x 6 = 300 + 360
    }

    public function test_slab_tariff_over_all_bands(): void
    {
        $rate = $this->flatRate(0, ['mode' => 'slab', 'slabs' => [['up_to' => 75, 'rate' => 4], ['up_to' => 200, 'rate' => 6], ['up_to' => null, 'rate' => 10]]]);

        $this->assertSame(155000, $this->svc()->cost($rate, 250));   // 75x4 + 125x6 + 50x10 = 300 + 750 + 500
        $this->assertSame(0, $this->svc()->cost($rate, 0));
        // the last band is also used when it is not open-ended
        $capped = $this->flatRate(0, ['mode' => 'slab', 'slabs' => [['up_to' => 100, 'rate' => 5]]]);
        $this->assertSame(75000, $this->svc()->cost($capped, 150));
    }

    public function test_rate_lookup_prefers_the_building_and_ignores_future_or_inactive_tariffs(): void
    {
        $global = $this->flatRate(8, ['effective_from' => '2020-01-01']);
        $this->assertSame($global->id, $this->svc()->rateFor($this->b1->id, 'electricity', $this->month)->id);

        $own = $this->flatRate(9, ['building_id' => $this->b1->id, 'effective_from' => '2021-01-01']);
        $this->assertSame($own->id, $this->svc()->rateFor($this->b1->id, 'electricity', $this->month)->id);
        $this->assertSame($global->id, $this->svc()->rateFor($this->b2->id, 'electricity', $this->month)->id);

        $newer = $this->flatRate(12, ['building_id' => $this->b1->id, 'effective_from' => now()->addMonths(2)->toDateString()]);
        $this->assertSame($own->id, $this->svc()->rateFor($this->b1->id, 'electricity', $this->month)->id);   // not started yet

        $own->update(['is_active' => false]);
        $this->assertSame($global->id, $this->svc()->rateFor($this->b1->id, 'electricity', $this->month)->id);
        $this->assertNull($this->svc()->rateFor($this->b1->id, 'gas', $this->month));
        $this->assertNotNull($newer);
    }

    // ---- billing ---------------------------------------------------------

    private function billingFor(?Lease $lease = null): Bill
    {
        return app(BillingService::class)->generateForLease($lease ?? $this->lease, $this->month, $this->owner);
    }

    public function test_reading_is_charged_on_the_tenants_bill(): void
    {
        $this->flatRate(10);
        $this->read($this->meter(), $this->month, 1100);   // 100 units x 10

        $bill = $this->billingFor();
        $item = $bill->items->firstWhere('kind', 'utility');

        $this->assertNotNull($item);
        $this->assertSame('1000.00', $item->amount);
        $this->assertSame('100.000', $item->qty);
        $this->assertStringContainsString('1000 → 1100', $item->description);
        $this->assertSame('11000.00', $bill->total);   // rent 10000 + electricity 1000
    }

    public function test_a_reading_is_never_charged_twice_and_late_readings_can_be_added_to_the_draft(): void
    {
        $this->flatRate(10);
        $bill = $this->billingFor();   // no reading yet
        $this->assertSame('10000.00', $bill->total);

        $this->read($this->meter(), $this->month, 1050);
        $service = app(BillingService::class);
        $this->assertSame(1, $service->refreshUtilities($bill));
        $this->assertSame(0, $service->refreshUtilities($bill));   // again: nothing new
        $this->assertSame('10500.00', $bill->fresh()->total);
        $this->assertSame(1, $bill->items()->where('kind', 'utility')->count());
    }

    public function test_billed_reading_is_locked_but_freed_when_the_draft_is_discarded(): void
    {
        $this->flatRate(10);
        $m = $this->meter();
        $this->read($m, $this->month, 1100);
        $bill = $this->billingFor();

        try {
            $this->read($m, $this->month, 1200);
            $this->fail('Billed reading must be locked');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reading', $e->errors());
        }

        app(BillingService::class)->discard($bill);
        $this->assertSame('200.000', $this->read($m, $this->month, 1200)->consumption);
    }

    public function test_main_common_and_unrelated_meters_are_not_charged_and_no_tariff_means_no_line(): void
    {
        $m = $this->meter();
        $this->read($m, $this->month, 1100);
        $this->read($this->meter(['unit_id' => null, 'is_billable' => false, 'name' => 'Pump']), $this->month, 1500);
        $this->read($this->meter(['unit_id' => null, 'is_main' => true, 'is_billable' => false]), $this->month, 5000);

        $this->assertSame('10000.00', $this->billingFor()->total);   // no tariff at all

        $this->flatRate(10);
        $other = $this->lease($this->unit($this->b1));
        $this->assertSame('10000.00', $this->billingFor($other)->total);   // another tenant's bill is untouched
    }

    public function test_other_utilities_use_their_own_tariff(): void
    {
        $this->flatRate(10);
        $this->flatRate(40, ['type' => 'water']);
        $this->read($this->meter(), $this->month, 1010);
        $this->read($this->meter(['type' => 'water', 'initial_reading' => 0]), $this->month, 5);

        $items = $this->billingFor()->items->where('kind', 'utility');
        $this->assertEqualsCanonicalizing(['100.00', '200.00'], $items->pluck('amount')->all());
    }

    // ---- reconciliation --------------------------------------------------

    public function test_reconciliation_compares_the_main_meter_with_the_sub_meters(): void
    {
        $main = $this->meter(['unit_id' => null, 'is_main' => true, 'is_billable' => false, 'initial_reading' => 0]);
        $a = $this->meter(['initial_reading' => 0]);
        $b = $this->meter(['unit_id' => $this->unit($this->b1)->id, 'initial_reading' => 0]);
        $pump = $this->meter(['unit_id' => null, 'is_billable' => false, 'initial_reading' => 0]);

        $this->read($main, $this->month, 1000);
        $this->read($a, $this->month, 400);
        $this->read($b, $this->month, 450);
        $r = $this->svc()->reconcile($this->b1->id, $this->month, 'electricity');
        $this->assertSame('incomplete', $r['status']);   // pump has no reading yet
        $this->assertSame([$pump->id], collect($r['missing'])->pluck('id')->all());

        $this->read($pump, $this->month, 100);   // 400 + 450 + 100 = 950 of 1000 -> 5% loss
        $r = $this->svc()->reconcile($this->b1->id, $this->month, 'electricity');
        $this->assertSame('ok', $r['status']);
        $this->assertEquals(50, $r['loss']);
        $this->assertEquals(5.0, $r['loss_pct']);

        $this->read($pump, $this->month, 10);   // 860 of 1000 -> 14%: still fine
        $this->assertSame('ok', $this->svc()->reconcile($this->b1->id, $this->month, 'electricity')['status']);

        $this->read($a, $this->month, 200);   // 660 of 1000 -> 34% lost
        $r = $this->svc()->reconcile($this->b1->id, $this->month, 'electricity');
        $this->assertSame('check', $r['status']);
        $this->assertEquals(34.0, $r['loss_pct']);

        $this->read($a, $this->month, 900);   // sub-meters add up to more than the main meter
        $this->assertSame('check', $this->svc()->reconcile($this->b1->id, $this->month, 'electricity')['status']);
    }

    public function test_reconciliation_without_a_main_meter(): void
    {
        $this->read($this->meter(['initial_reading' => 0]), $this->month, 10);
        $this->assertSame('no_main', $this->svc()->reconcile($this->b1->id, $this->month, 'electricity')['status']);
    }

    // ---- HTTP ------------------------------------------------------------

    public function test_reading_sheet_access(): void
    {
        $this->actingAs($this->guard)->get('/rental/meters')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/rental/meters')->assertOk();
        $this->actingAs($this->caretaker)->get('/rental/meters/setup')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/rental/meters/rates')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/rental/meters/reconcile')->assertForbidden();
        $this->actingAs($this->manager)->get('/rental/meters/setup')->assertOk();
        $this->actingAs($this->manager)->get('/rental/meters/rates')->assertOk();
        $this->actingAs($this->manager)->get('/rental/meters/reconcile')->assertOk();
    }

    public function test_sheet_lists_meters_with_previous_reading_and_progress(): void
    {
        $m = $this->meter();
        $this->meter(['unit_id' => null, 'is_main' => true, 'is_billable' => false]);
        $this->read($m, $this->prev(1), 1100);
        $this->read($m, $this->month, 1180);

        $p = $this->actingAs($this->caretaker)->get('/rental/meters?month='.$this->month)->assertOk()->viewData('page')['props'];

        $this->assertSame(['done' => 1, 'total' => 2, 'flagged' => 0], $p['progress']);
        $row = collect($p['rows'])->firstWhere('meter_id', $m->id);
        $this->assertSame('1100.000', $row['previous']);
        $this->assertSame('80.000', $row['reading']['consumption']);
        $this->assertSame($this->lease->tenant->name, $row['tenant']);
        $this->assertSame(['electricity'], $p['missingRates']);   // no tariff set yet
    }

    public function test_caretaker_enters_a_reading_with_a_photo(): void
    {
        $m = $this->meter();

        $this->actingAs($this->caretaker)->post('/rental/meters/readings', [
            'meter_id' => $m->id, 'month' => $this->month, 'reading' => 1075, 'reading_date' => today()->toDateString(),
            'photo' => UploadedFile::fake()->image('meter.jpg'),
        ])->assertRedirect();

        $r = MeterReading::firstOrFail();
        $this->assertSame('75.000', $r->consumption);
        $this->assertSame($this->caretaker->id, $r->entered_by);
        Storage::disk('local')->assertExists($r->photo_path);

        $this->actingAs($this->caretaker)->get("/rental/meters/readings/{$r->id}/photo")->assertOk();
        $this->actingAs($this->staff('caretaker', [$this->b2]))->get("/rental/meters/readings/{$r->id}/photo")->assertForbidden();
    }

    public function test_reading_rules_over_http(): void
    {
        $m = $this->meter();
        $other = $this->meter(['building_id' => $this->b2->id, 'unit_id' => null]);
        $post = fn (array $o) => $this->actingAs($this->caretaker)->post('/rental/meters/readings', $o + ['meter_id' => $m->id, 'month' => $this->month, 'reading' => 1100, 'reading_date' => today()->toDateString()]);

        $post(['meter_id' => $other->id])->assertForbidden();
        $post(['month' => now()->addMonth()->format('Y-m')])->assertSessionHasErrors('month');
        $post(['month' => 'December'])->assertSessionHasErrors('month');
        $post(['reading_date' => today()->addDay()->toDateString()])->assertSessionHasErrors('reading_date');
        $post(['reading' => 500])->assertSessionHasErrors('reading');   // lower than initial 1000
        $post(['special' => 'weird'])->assertSessionHasErrors('special');
        $this->assertSame(0, MeterReading::count());

        $post([])->assertSessionHasNoErrors();
        $this->assertSame(1, MeterReading::count());
    }

    public function test_meter_setup_rules(): void
    {
        $base = ['building_id' => $this->b1->id, 'type' => 'electricity', 'meter_no' => 'E-1', 'is_main' => false, 'is_billable' => true, 'multiplier' => 1, 'digits' => 6, 'initial_reading' => 0, 'is_active' => true];
        $post = fn (array $o = []) => $this->actingAs($this->manager)->post('/rental/meters/setup', $o + $base);

        $this->actingAs($this->caretaker)->post('/rental/meters/setup', $base)->assertForbidden();
        $post(['building_id' => $this->b2->id])->assertForbidden();

        $post(['unit_id' => $this->unit->id])->assertRedirect();
        $this->assertTrue(Meter::firstOrFail()->is_billable);

        $post(['unit_id' => $this->unit->id])->assertSessionHasErrors('meter_no');   // same number twice
        $post(['meter_no' => 'E-2', 'unit_id' => $this->unit($this->b2)->id])->assertSessionHasErrors('unit_id');   // unit of another building

        // the incoming meter belongs to nobody and is never charged
        $post(['meter_no' => 'MAIN', 'is_main' => true, 'unit_id' => $this->unit->id])->assertRedirect();
        $main = Meter::where('meter_no', 'MAIN')->firstOrFail();
        $this->assertNull($main->unit_id);
        $this->assertFalse($main->is_billable);

        // common-area meter (no unit) is not billable either
        $post(['meter_no' => 'PUMP'])->assertRedirect();
        $this->assertFalse(Meter::where('meter_no', 'PUMP')->firstOrFail()->is_billable);
    }

    public function test_a_meter_with_readings_keeps_its_history(): void
    {
        $m = $this->meter();
        $this->read($m, $this->month, 1100);

        // identity fields are frozen once there are readings
        $this->actingAs($this->manager)->put("/rental/meters/setup/{$m->id}", [
            'building_id' => $this->b1->id, 'unit_id' => $this->unit->id, 'type' => 'gas', 'meter_no' => $m->meter_no, 'is_main' => false, 'is_billable' => true,
            'multiplier' => 5, 'digits' => 8, 'initial_reading' => 7, 'is_active' => true, 'name' => 'Kitchen',
        ])->assertRedirect();
        $m->refresh();
        $this->assertSame('electricity', $m->type);
        $this->assertSame('1000.000', $m->initial_reading);
        $this->assertSame('Kitchen', $m->name);

        $this->actingAs($this->manager)->delete("/rental/meters/setup/{$m->id}")->assertRedirect();
        $this->assertFalse($m->fresh()->is_active);
        $this->assertSame(1, MeterReading::count());

        $empty = $this->meter();
        $this->actingAs($this->manager)->delete("/rental/meters/setup/{$empty->id}")->assertRedirect();
        $this->assertNull(Meter::withTrashed()->find($empty->id));
    }

    public function test_tariff_management_and_scope(): void
    {
        $flat = ['type' => 'electricity', 'mode' => 'flat', 'rate' => 9.5, 'service_charge' => 0, 'min_charge' => 0, 'vat_pct' => 5, 'effective_from' => '2026-01-01', 'is_active' => true];

        // a manager only sets tariffs of their own building
        $this->actingAs($this->manager)->post('/rental/meters/rates', $flat)->assertSessionHasErrors('building_id');
        $this->actingAs($this->manager)->post('/rental/meters/rates', $flat + ['building_id' => $this->b2->id])->assertForbidden();
        $this->actingAs($this->manager)->post('/rental/meters/rates', $flat + ['building_id' => $this->b1->id])->assertRedirect();

        // the owner may set the all-building tariff
        $this->actingAs($this->owner)->post('/rental/meters/rates', $flat)->assertRedirect();
        $global = UtilityRate::whereNull('building_id')->firstOrFail();
        $this->actingAs($this->manager)->put("/rental/meters/rates/{$global->id}", $flat + ['building_id' => $this->b1->id])->assertForbidden();
        $this->actingAs($this->manager)->delete("/rental/meters/rates/{$global->id}")->assertForbidden();

        $own = UtilityRate::where('building_id', $this->b1->id)->firstOrFail();
        $this->actingAs($this->manager)->put("/rental/meters/rates/{$own->id}", array_merge($flat, ['building_id' => $this->b1->id, 'rate' => 11]))->assertRedirect();
        $this->assertSame('11.0000', $own->fresh()->rate);
    }

    public function test_slab_tariff_validation_and_ordering(): void
    {
        $slab = ['building_id' => $this->b1->id, 'type' => 'electricity', 'mode' => 'slab', 'service_charge' => 0, 'min_charge' => 0, 'vat_pct' => 0, 'effective_from' => '2026-01-01', 'is_active' => true];
        $post = fn (array $slabs) => $this->actingAs($this->manager)->post('/rental/meters/rates', $slab + ['slabs' => $slabs]);

        $post([])->assertSessionHasErrors('slabs');
        $post([['up_to' => 75, 'rate' => 4], ['up_to' => 75, 'rate' => 5]])->assertSessionHasErrors('slabs');
        $post([['up_to' => null, 'rate' => 4], ['up_to' => null, 'rate' => 5]])->assertSessionHasErrors('slabs');
        $this->assertSame(0, UtilityRate::count());

        $post([['up_to' => '', 'rate' => 10], ['up_to' => 200, 'rate' => 6], ['up_to' => 75, 'rate' => 4]])->assertRedirect();
        $this->assertEquals([75, 200, null], collect(UtilityRate::firstOrFail()->slabs)->pluck('up_to')->all());
    }

    public function test_reconcile_page(): void
    {
        $main = $this->meter(['unit_id' => null, 'is_main' => true, 'is_billable' => false, 'initial_reading' => 0]);
        $this->read($main, $this->month, 1000);

        $p = $this->actingAs($this->manager)->get("/rental/meters/reconcile?building_id={$this->b1->id}&month={$this->month}")->assertOk()->viewData('page')['props'];
        $this->assertCount(1, $p['results']);
        $this->assertSame('electricity', $p['results'][0]['type']);
    }

    public function test_bill_page_can_pick_up_late_readings(): void
    {
        $this->flatRate(10);
        $bill = $this->billingFor();
        $this->read($this->meter(), $this->month, 1020);

        $this->actingAs($this->caretaker)->post("/rental/bills/{$bill->id}/utilities")->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/bills/{$bill->id}/utilities")->assertRedirect();
        $this->assertSame('10200.00', $bill->fresh()->total);
    }
}
