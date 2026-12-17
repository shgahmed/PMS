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
use Modules\Rental\Reports\TaxReport;
use Modules\Rental\Services\BillingService;
use Tests\TestCase;

/** The tax summary of the report center: rental income, VAT on commercial rent, holding tax, running costs. */
class TaxReportTest extends TestCase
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
            'type' => 'mixed', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    /** A running lease on a unit of the given category, billed for each of the months (Y-m). */
    private function let(Building $b, string $category, int $rent, int $service, array $months): Lease
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $n = ++$this->seq;
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "T$n", 'status' => 'occupied', 'type' => $category === 'commercial' ? 'shop' : 'flat', 'category' => $category]);
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170002'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => "TX-$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(8)->startOfMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => $rent, 'service_charge' => $service, 'due_day' => 5, 'status' => 'active',
        ]);

        $billing = app(BillingService::class);
        foreach ($months as $m) {
            $billing->issue($billing->generateForLease($lease, $m, $this->owner));
        }

        return $lease;
    }

    private function spend(?Building $b, string $category, int $amount, string $date): void
    {
        app(ExpenseService::class)->create([
            'building_id' => $b?->id, 'category_id' => ExpenseCategory::where('name', $category)->firstOrFail()->id,
            'date' => $date, 'amount' => $amount, 'payment_method' => 'cash',
        ], $this->owner);
    }

    /** @return array<string, mixed> */
    private function report(User $user, array $query = []): array
    {
        $query += ['from' => today()->subMonths(2)->startOfMonth()->toDateString(), 'to' => today()->endOfMonth()->toDateString()];

        return $this->actingAs($user)->get(route('core.reports.show', ['key' => 'tax'] + $query))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Reports/Show'))->inertiaProps()['result'];
    }

    private function seedYear(): void
    {
        $this_ = today()->format('Y-m');
        $last = today()->subMonth()->format('Y-m');
        $old = today()->subMonths(5)->format('Y-m');

        $this->let($this->b1, 'residential', 10000, 500, [$this_]);
        $this->let($this->b1, 'commercial', 20000, 0, [$this_, $last, $old]);   // the oldest bill is outside the period

        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 1000, 'date' => today()->toDateString()]);
        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 7000, 'date' => today()->subMonths(6)->toDateString()]);

        $this->spend($this->b1, 'Government / Tax', 3000, today()->toDateString());   // holding tax
        $this->spend($this->b1, 'Lift', 1500, today()->toDateString());
        $this->spend($this->b1, 'Lift', 9999, today()->subMonths(6)->toDateString());   // outside the period
    }

    public function test_income_vat_holding_tax_and_surplus_of_a_building(): void
    {
        $this->seedYear();

        $r = $this->report($this->owner);
        $row = collect($r['rows'])->firstWhere('building', 'B1');

        $this->assertSame('50000.00', $row['rent']);          // 10000 + 20000 x 2
        $this->assertSame('500.00', $row['service']);
        $this->assertSame('1000.00', $row['other_income']);
        $this->assertSame('51500.00', $row['gross']);
        $this->assertSame('40000.00', $row['vat_base']);      // only the shop
        $this->assertSame('6000.00', $row['vat']);            // 15% on top
        $this->assertSame('3000.00', $row['holding_tax']);
        $this->assertSame('1500.00', $row['costs']);
        $this->assertSame('47000.00', $row['surplus']);

        $this->assertSame('47000.00', $r['totals']['surplus']);
        $this->assertSame(['building', 'rent', 'service', 'other_income', 'gross', 'vat_base', 'vat', 'holding_tax', 'costs', 'surplus'], array_column($r['columns'], 'key'));
        $this->assertStringContainsString('15%', $r['note']);
    }

    public function test_vat_already_inside_the_rent_comes_out_of_the_surplus(): void
    {
        config(['cpms.tax.vat_inclusive' => true]);
        $this->seedYear();

        $row = collect($this->report($this->owner)['rows'])->firstWhere('building', 'B1');

        $this->assertSame('5217.39', $row['vat']);            // 40000 x 15 / 115
        $this->assertSame('41782.61', $row['surplus']);       // 47000 less that VAT
    }

    public function test_which_units_carry_vat_and_the_rate_are_settings(): void
    {
        config(['cpms.tax.vat_categories' => ['commercial', 'mixed', 'residential'], 'cpms.tax.vat_percent' => 10]);
        $this->seedYear();

        $row = collect($this->report($this->owner)['rows'])->firstWhere('building', 'B1');
        $this->assertSame('50500.00', $row['vat_base']);
        $this->assertSame('5050.00', $row['vat']);

        config(['cpms.tax.vat_percent' => 0]);
        $r = $this->report($this->owner);
        $this->assertNotContains('vat', array_column($r['columns'], 'key'));   // no VAT, no column
    }

    public function test_the_holding_tax_category_is_a_setting(): void
    {
        config(['cpms.tax.holding_tax_category' => 'Lift']);
        $this->seedYear();

        $row = collect($this->report($this->owner)['rows'])->firstWhere('building', 'B1');
        $this->assertSame('1500.00', $row['holding_tax']);
        $this->assertSame('3000.00', $row['costs']);
    }

    public function test_months_outside_the_period_are_left_out_and_empty_buildings_are_not_listed(): void
    {
        $this->seedYear();
        $this->let($this->b2, 'residential', 8000, 0, [today()->subMonths(5)->format('Y-m')]);   // only an old bill

        $r = $this->report($this->owner);
        $this->assertSame(['B1'], array_column($r['rows'], 'building'));

        $wide = $this->report($this->owner, ['from' => today()->subMonths(6)->startOfMonth()->toDateString()]);
        $this->assertSame(['B1', 'B2'], array_column($wide['rows'], 'building'));
        $this->assertSame('8000.00', collect($wide['rows'])->firstWhere('building', 'B1')['other_income']);   // 1000 now and 7000 six months ago
        $this->assertSame('8000.00', collect($wide['rows'])->firstWhere('building', 'B2')['rent']);
    }

    public function test_drafts_and_cancelled_bills_are_not_income(): void
    {
        $lease = $this->let($this->b1, 'residential', 10000, 0, []);
        $billing = app(BillingService::class);
        $billing->generateForLease($lease, today()->format('Y-m'), $this->owner);   // left as a draft

        $this->assertSame([], $this->report($this->owner)['rows']);
    }

    public function test_head_office_costs_get_their_own_line_for_the_owner(): void
    {
        $this->spend(null, 'Office / Admin', 700, today()->toDateString());

        $r = $this->report($this->owner);
        $this->assertSame(__('reports.head_office'), $r['rows'][0]['building']);
        $this->assertSame('700.00', $r['rows'][0]['costs']);
        $this->assertSame('-700.00', $r['rows'][0]['surplus']);

        $only = $this->report($this->owner, ['building_id' => 'head_office']);
        $this->assertCount(1, $only['rows']);

        $this->assertSame([], $this->report($this->owner, ['building_id' => $this->b1->id])['rows']);
    }

    public function test_a_building_manager_sees_only_his_building(): void
    {
        $this->seedYear();
        $this->let($this->b2, 'residential', 9000, 0, [today()->format('Y-m')]);
        $this->spend(null, 'Office / Admin', 700, today()->toDateString());

        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $manager->buildings()->attach($this->b1->id);

        $r = $this->report($manager);
        $this->assertSame(['B1'], array_column($r['rows'], 'building'));
        $this->actingAs($manager)->get(route('core.reports.show', ['key' => 'tax', 'building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($manager)->get(route('core.reports.show', ['key' => 'tax', 'building_id' => 'head_office']))->assertForbidden();

        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $this->actingAs($caretaker)->get(route('core.reports.show', ['key' => 'tax']))->assertForbidden();
    }

    public function test_the_report_opens_on_the_running_financial_year_and_offers_the_last_ones(): void
    {
        $page = $this->actingAs($this->owner)->get(route('core.reports.show', ['key' => 'tax']))->assertOk()->inertiaProps();

        $startYear = today()->month >= 7 ? today()->year : today()->year - 1;
        $this->assertSame("$startYear-07-01", $page['values']['from']);
        $this->assertSame(($startYear + 1).'-06-30', $page['values']['to']);

        $this->assertCount(3, $page['presets']);
        $this->assertSame(($startYear - 1).'-07-01', $page['presets'][1]['from']);
        $this->assertSame($startYear.'-06-30', $page['presets'][1]['to']);
        $this->assertStringContainsString($startYear.'-'.substr((string) ($startYear + 1), -2), $page['presets'][0]['label']);

        // other reports keep opening on the month so far, with no presets
        $other = $this->actingAs($this->owner)->get(route('core.reports.show', ['key' => 'expenses']))->inertiaProps();
        $this->assertSame(today()->startOfMonth()->toDateString(), $other['values']['from']);
        $this->assertSame([], $other['presets']);
    }

    public function test_the_financial_year_can_start_in_january(): void
    {
        config(['cpms.tax.fiscal_year_start_month' => 1]);

        [$from, $to] = (new TaxReport)->defaultPeriod();
        $this->assertSame(today()->year.'-01-01', $from->toDateString());
        $this->assertSame(today()->year.'-12-31', $to->toDateString());
        $this->assertStringContainsString((string) today()->year, (new TaxReport)->presets()[0][0]);
    }

    public function test_it_downloads_and_has_words_in_both_languages(): void
    {
        $this->seedYear();

        $res = $this->actingAs($this->owner)->get(route('core.reports.export', ['key' => 'tax', 'format' => 'csv', 'from' => today()->subMonths(2)->startOfMonth()->toDateString(), 'to' => today()->endOfMonth()->toDateString()]))->assertOk();
        $this->assertStringContainsString('47000.00', $res->getContent());
        $this->actingAs($this->owner)->get(route('core.reports.export', ['key' => 'tax', 'format' => 'xlsx']))->assertOk();

        foreach (['en', 'bn'] as $locale) {
            foreach (['tax.title', 'tax.desc', 'tax.basis', 'tax.vat_exclusive', 'tax.vat_inclusive', 'tax.holding', 'tax.surplus', 'tax_year', 'col.service', 'col.other_income', 'col.gross', 'col.vat_base', 'col.vat', 'col.holding_tax', 'col.costs', 'col.surplus'] as $key) {
                $this->assertNotSame("reports.$key", __("reports.$key", [], $locale), "$locale $key");
            }
        }
    }
}
