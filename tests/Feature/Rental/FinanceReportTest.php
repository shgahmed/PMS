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
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class FinanceReportTest extends TestCase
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

    private function pay(Building $b, float $amount, string $date): Payment
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => 'A'.random_int(1, 9999), 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => 'T', 'phone' => '017'.random_int(10000000, 99999999), 'type' => 'family']);
        Lease::create([
            'lease_no' => 'LS-'.random_int(1, 999999), 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'rent' => 1000, 'due_day' => 5, 'status' => 'active',
        ]);

        return app(PaymentService::class)->receive($tenant, $b->id, ['amount' => $amount, 'date' => $date, 'method' => 'cash'], $this->owner);
    }

    private function expense(?Building $b, string $category, float $amount, string $date): void
    {
        app(ExpenseService::class)->create([
            'building_id' => $b?->id, 'category_id' => ExpenseCategory::where('name', $category)->firstOrFail()->id,
            'date' => $date, 'amount' => $amount, 'payment_method' => 'cash',
        ], $this->owner);
    }

    public function test_income_expense_report_adds_up_per_building(): void
    {
        // Dec 2026 - the month under test
        $this->pay($this->b1, 10000, '2026-12-03');
        $reversed = $this->pay($this->b1, 777, '2026-12-04');
        app(PaymentService::class)->reverse($reversed, 'bounced', $this->owner);   // must not count
        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 2500, 'date' => '2026-12-10', 'created_by' => $this->owner->id]);
        $this->expense($this->b1, 'Lift', 3000, '2026-12-05');
        $this->expense($this->b1, 'Capital Expense (Renovation)', 40000, '2026-12-06');
        $this->expense($this->b2, 'Lift', 500, '2026-12-07');
        $this->expense(null, 'Office / Admin', 1000, '2026-12-08');
        // outside the range
        $this->expense($this->b1, 'Lift', 99999, '2026-11-30');

        $response = $this->actingAs($this->owner)->get('/rental/reports?from=2026-12-01&to=2026-12-31')->assertOk();
        $page = $response->viewData('page')['props'];

        $b1 = collect($page['rows'])->firstWhere('building_id', $this->b1->id);
        $this->assertSame('10000.00', $b1['rent']);
        $this->assertSame('2500.00', $b1['other']);
        $this->assertSame('12500.00', $b1['income']);
        $this->assertSame('3000.00', $b1['operating']);
        $this->assertSame('9500.00', $b1['net']);
        $this->assertSame('40000.00', $b1['capital']);

        $head = collect($page['rows'])->firstWhere('building_id', null);
        $this->assertSame('1000.00', $head['operating']);

        $this->assertSame('12500.00', $page['totals']['income']);
        $this->assertSame('4500.00', $page['totals']['operating']);
        $this->assertSame('8000.00', $page['totals']['net']);

        $dec = $page['monthly'][11];
        $this->assertSame('12500.00', $dec['income']);
        $this->assertSame('4500.00', $dec['operating']);
        $nov = $page['monthly'][10];
        $this->assertSame('99999.00', $nov['operating']);
    }

    public function test_first_and_last_day_of_the_range_are_included(): void
    {
        $this->pay($this->b1, 100, '2026-12-01');
        $this->pay($this->b1, 200, '2026-12-31');
        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 50, 'date' => '2026-12-31']);
        $this->expense($this->b1, 'Lift', 30, '2026-12-31');

        $page = $this->actingAs($this->owner)->get('/rental/reports?from=2026-12-01&to=2026-12-31')->viewData('page')['props'];

        $this->assertSame('350.00', $page['totals']['income']);
        $this->assertSame('30.00', $page['totals']['operating']);
        $this->assertSame('350.00', $page['monthly'][11]['income']);
    }

    public function test_report_is_limited_to_the_users_buildings(): void
    {
        $this->pay($this->b1, 100, '2026-12-03');
        $this->pay($this->b2, 900, '2026-12-03');

        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $manager->buildings()->attach($this->b1->id);

        $page = $this->actingAs($manager)->get('/rental/reports?from=2026-12-01&to=2026-12-31')->assertOk()->viewData('page')['props'];

        $this->assertCount(1, $page['rows']);          // no head-office row either
        $this->assertSame('100.00', $page['totals']['income']);
    }

    public function test_other_income_crud_and_permissions(): void
    {
        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->b1->id);

        $this->actingAs($caretaker)->get('/rental/income')->assertForbidden();
        $this->actingAs($caretaker)->get('/rental/reports')->assertForbidden();

        $this->actingAs($this->owner)->post('/rental/income', [
            'building_id' => $this->b1->id, 'source' => 'billboard', 'amount' => 700, 'date' => '2026-12-01',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post('/rental/income', [
            'building_id' => $this->b1->id, 'source' => 'lottery', 'amount' => 700, 'date' => '2026-12-01',
        ])->assertSessionHasErrors('source');

        $income = OtherIncome::firstOrFail();
        $this->actingAs($this->owner)->get('/rental/income')->assertOk();
        $this->actingAs($this->owner)->delete("/rental/income/{$income->id}");
        $this->assertSame(0, OtherIncome::count());
    }
}
