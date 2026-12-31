<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\MaintenanceLog;
use Modules\Rental\Models\MaintenanceSchedule;
use Modules\Rental\Services\AssetService;
use Tests\TestCase;

class AssetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private User $otherManager;

    private Building $b1;

    private Building $b2;

    private AssetService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->user('building_manager', [$this->b1]);
        $this->caretaker = $this->user('caretaker', [$this->b1]);
        $this->otherManager = $this->user('building_manager', [$this->b2]);

        $this->service = app(AssetService::class);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function user(string $role, array $buildings): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach(collect($buildings)->pluck('id'));

        return $u;
    }

    private function asset(?Building $b = null, array $attrs = []): Asset
    {
        return Asset::create($attrs + ['building_id' => ($b ?? $this->b1)->id, 'name' => 'Lift A', 'category' => 'lift', 'status' => 'active']);
    }

    private function schedule(Asset $a, array $attrs = []): MaintenanceSchedule
    {
        return $this->service->saveSchedule($a, $attrs + ['title' => 'Quarterly service', 'every' => 3, 'unit' => 'month', 'next_due_on' => today()->addDays(10)->toDateString()]);
    }

    // ---- register ---------------------------------------------------------------------------

    public function test_a_manager_registers_an_asset_in_their_own_building_only(): void
    {
        $payload = ['department' => 'generator', 'category' => 'generator', 'status' => 'active', 'warranty_until' => today()->addYear()->toDateString()];

        $this->actingAs($this->manager)->post('/rental/assets', $payload + ['building_id' => $this->b1->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('rental_assets', ['name' => 'Generator', 'department' => 'generator', 'building_id' => $this->b1->id]);

        $this->actingAs($this->manager)->post('/rental/assets', $payload + ['building_id' => $this->b2->id])->assertForbidden();
        $this->actingAs($this->caretaker)->post('/rental/assets', $payload + ['building_id' => $this->b1->id])->assertForbidden();
    }

    public function test_warranty_cannot_end_before_installation(): void
    {
        $this->actingAs($this->manager)->post('/rental/assets', [
            'building_id' => $this->b1->id, 'department' => 'plumbing', 'category' => 'pump', 'status' => 'active',
            'installed_on' => '2026-05-01', 'warranty_until' => '2026-04-01',
        ])->assertSessionHasErrors('warranty_until');
    }

    public function test_assets_are_visible_per_building(): void
    {
        $mine = $this->asset($this->b1, ['name' => 'Mine']);
        $theirs = $this->asset($this->b2, ['name' => 'Theirs']);

        $names = collect($this->actingAs($this->manager)->get('/rental/assets')->assertOk()->viewData('page')['props']['assets']['data'])->pluck('name')->all();
        $this->assertSame(['Mine'], $names);

        $this->actingAs($this->manager)->get("/rental/assets/{$theirs->id}")->assertForbidden();
        $this->actingAs($this->manager)->get("/rental/assets/{$mine->id}")->assertOk();
        $this->actingAs($this->caretaker)->get("/rental/assets/{$mine->id}")->assertOk();   // can look
        $this->actingAs($this->caretaker)->get("/rental/assets/{$mine->id}/edit")->assertForbidden();
    }

    public function test_asset_with_history_is_retired_not_deleted(): void
    {
        $used = $this->asset();
        $s = $this->schedule($used);
        $this->service->perform($used, $s, ['done_on' => today()->toDateString()], $this->manager);
        $fresh = $this->asset($this->b1, ['name' => 'Fresh']);

        $this->actingAs($this->manager)->delete("/rental/assets/{$used->id}");
        $this->assertSame('retired', $used->fresh()->status);
        $this->assertFalse($s->fresh()->is_active);

        $this->actingAs($this->manager)->delete("/rental/assets/{$fresh->id}");
        $this->assertNull(Asset::find($fresh->id));
    }

    // ---- schedules and doing the work ------------------------------------------------------

    public function test_finishing_a_job_moves_the_schedule_forward(): void
    {
        $asset = $this->asset();
        $s = $this->schedule($asset, ['next_due_on' => today()->subDays(5)->toDateString()]);
        $this->assertTrue($s->fresh()->isOverdue());

        $log = $this->service->perform($asset, $s, ['done_on' => '2026-01-31', 'note' => 'Oil changed'], $this->caretaker);

        $s = $s->fresh();
        $this->assertSame('2026-01-31', $s->last_done_on->toDateString());
        $this->assertSame('2026-04-30', $s->next_due_on->toDateString());   // +3 months, month end respected
        $this->assertSame('preventive', $log->type);
        $this->assertSame($this->caretaker->id, $log->done_by);
    }

    public function test_intervals_in_days_weeks_and_years(): void
    {
        $asset = $this->asset();
        $day = $this->schedule($asset, ['every' => 10, 'unit' => 'day']);
        $week = $this->schedule($asset, ['every' => 2, 'unit' => 'week']);
        $year = $this->schedule($asset, ['every' => 1, 'unit' => 'year']);

        foreach ([$day, $week, $year] as $s) {
            $this->service->perform($asset, $s, ['done_on' => '2026-02-28'], $this->manager);
        }

        $this->assertSame('2026-03-10', $day->fresh()->next_due_on->toDateString());
        $this->assertSame('2026-03-14', $week->fresh()->next_due_on->toDateString());
        $this->assertSame('2027-02-28', $year->fresh()->next_due_on->toDateString());
    }

    public function test_an_older_job_entered_late_does_not_move_the_schedule_back(): void
    {
        $asset = $this->asset();
        $s = $this->schedule($asset);

        $this->service->perform($asset, $s, ['done_on' => '2026-06-01'], $this->manager);
        $this->service->perform($asset, $s, ['done_on' => '2026-03-01'], $this->manager);

        $this->assertSame('2026-06-01', $s->fresh()->last_done_on->toDateString());
        $this->assertSame('2026-09-01', $s->fresh()->next_due_on->toDateString());
        $this->assertSame(2, MaintenanceLog::count());
    }

    public function test_future_dates_and_foreign_schedules_are_rejected(): void
    {
        $asset = $this->asset();
        $other = $this->asset($this->b1, ['name' => 'Pump', 'category' => 'pump']);
        $s = $this->schedule($asset);

        try {
            $this->service->perform($asset, $s, ['done_on' => today()->addDay()->toDateString()], $this->manager);
            $this->fail('future');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('done_on', $e->errors());
        }

        $this->expectException(ValidationException::class);
        $this->service->perform($other, $s, ['done_on' => today()->toDateString()], $this->manager);
    }

    public function test_a_costly_job_books_an_expense_in_the_right_category(): void
    {
        $asset = $this->asset($this->b1, ['vendor_id' => null]);
        $s = $this->schedule($asset);

        $log = $this->service->perform($asset, $s, ['done_on' => today()->toDateString(), 'cost' => 2500, 'payment_method' => 'cash'], $this->manager);

        $expense = Expense::findOrFail($log->expense_id);
        $this->assertEquals(2500, $expense->amount);
        $this->assertSame($this->b1->id, $expense->building_id);
        $this->assertSame('Lift', $expense->category->name);
        $this->assertEquals(2500, $log->cost);
    }

    public function test_cost_needs_a_payment_method_and_the_right_permission(): void
    {
        $asset = $this->asset();
        $s = $this->schedule($asset);
        $guard = $this->user('guard', [$this->b1]);   // cannot book expenses

        try {
            $this->service->perform($asset, $s, ['done_on' => today()->toDateString(), 'cost' => 100], $this->manager);
            $this->fail('method missing');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_method', $e->errors());
        }

        try {
            $this->service->perform($asset, $s, ['done_on' => today()->toDateString(), 'cost' => 100, 'payment_method' => 'cash'], $guard);
            $this->fail('no permission');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cost', $e->errors());
        }

        $this->assertSame(0, MaintenanceLog::count());
        $this->assertSame(0, Expense::count());
    }

    public function test_job_form_with_photo_and_private_download(): void
    {
        $asset = $this->asset();
        $s = $this->schedule($asset);

        $this->actingAs($this->caretaker)->post("/rental/assets/{$asset->id}/perform", [
            'schedule_id' => $s->id, 'done_on' => today()->toDateString(), 'note' => 'Done',
            'photo' => UploadedFile::fake()->image('job.jpg'),
        ])->assertSessionHasNoErrors();

        $log = MaintenanceLog::firstOrFail();
        $this->assertNotNull($log->photo_path);
        Storage::disk('local')->assertExists($log->photo_path);

        $this->actingAs($this->manager)->get("/rental/assets/logs/{$log->id}/photo")->assertOk();
        $this->actingAs($this->otherManager)->get("/rental/assets/logs/{$log->id}/photo")->assertForbidden();
    }

    public function test_a_schedule_of_another_asset_is_refused_by_the_form(): void
    {
        $asset = $this->asset();
        $other = $this->asset($this->b1, ['name' => 'Pump']);
        $foreign = $this->schedule($other);

        $this->actingAs($this->manager)->post("/rental/assets/{$asset->id}/perform", ['schedule_id' => $foreign->id, 'done_on' => today()->toDateString()])
            ->assertSessionHasErrors('schedule_id');
        $this->assertSame(0, MaintenanceLog::count());
    }

    public function test_an_ad_hoc_repair_is_logged_without_a_schedule(): void
    {
        $asset = $this->asset();

        $this->actingAs($this->manager)->post("/rental/assets/{$asset->id}/perform", ['done_on' => today()->toDateString(), 'type' => 'repair', 'note' => 'Door sensor'])
            ->assertSessionHasNoErrors();

        $log = MaintenanceLog::firstOrFail();
        $this->assertSame('repair', $log->type);
        $this->assertNull($log->schedule_id);
    }

    public function test_assignee_must_have_access_to_the_building(): void
    {
        $asset = $this->asset();
        $payload = ['title' => 'Check', 'every' => 1, 'unit' => 'month', 'next_due_on' => today()->toDateString()];

        $this->actingAs($this->manager)->post("/rental/assets/{$asset->id}/schedules", $payload + ['assignee_id' => $this->otherManager->id])->assertSessionHasErrors('assignee_id');
        $this->actingAs($this->manager)->post("/rental/assets/{$asset->id}/schedules", $payload + ['assignee_id' => $this->caretaker->id])->assertSessionHasNoErrors();
        $this->assertSame(1, MaintenanceSchedule::count());
    }

    public function test_schedule_with_history_is_switched_off_not_deleted(): void
    {
        $asset = $this->asset();
        $used = $this->schedule($asset);
        $unused = $this->schedule($asset, ['title' => 'Unused']);
        $this->service->perform($asset, $used, ['done_on' => today()->toDateString()], $this->manager);

        $this->actingAs($this->manager)->delete("/rental/assets/{$asset->id}/schedules/{$used->id}");
        $this->actingAs($this->manager)->delete("/rental/assets/{$asset->id}/schedules/{$unused->id}");

        $this->assertFalse($used->fresh()->is_active);
        $this->assertNull(MaintenanceSchedule::find($unused->id));
    }

    // ---- board and dashboard ----------------------------------------------------------------

    public function test_the_board_lists_what_is_due_soonest_first_for_visible_buildings(): void
    {
        $a = $this->asset($this->b1, ['name' => 'Lift']);
        $retired = $this->asset($this->b1, ['name' => 'Old', 'status' => 'retired']);
        $foreign = $this->asset($this->b2, ['name' => 'Foreign']);

        $this->schedule($a, ['title' => 'Later', 'next_due_on' => today()->addDays(10)->toDateString()]);
        $this->schedule($a, ['title' => 'Overdue', 'next_due_on' => today()->subDays(3)->toDateString()]);
        $this->schedule($a, ['title' => 'Far', 'next_due_on' => today()->addDays(60)->toDateString()]);
        $this->schedule($retired, ['title' => 'Retired job', 'next_due_on' => today()->toDateString()]);
        $this->schedule($foreign, ['title' => 'Foreign job', 'next_due_on' => today()->toDateString()]);

        $rows = $this->actingAs($this->manager)->get('/rental/maintenance')->assertOk()->viewData('page')['props']['rows'];

        $this->assertSame(['Overdue', 'Later'], collect($rows)->pluck('title')->all());
        $this->assertTrue($rows[0]['overdue']);
        $this->assertSame(-3, $rows[0]['days']);

        $wide = $this->actingAs($this->manager)->get('/rental/maintenance?days=90')->viewData('page')['props']['rows'];
        $this->assertCount(3, $wide);
    }

    public function test_inactive_schedules_are_left_off_the_board(): void
    {
        $a = $this->asset();
        $s = $this->schedule($a, ['next_due_on' => today()->toDateString()]);
        $s->update(['is_active' => false]);

        $this->assertSame([], $this->actingAs($this->manager)->get('/rental/maintenance')->viewData('page')['props']['rows']);
    }

    public function test_dashboard_counts_overdue_due_soon_and_warranty(): void
    {
        $a = $this->asset($this->b1, ['warranty_until' => today()->addDays(30)->toDateString()]);
        $this->schedule($a, ['next_due_on' => today()->subDay()->toDateString()]);
        $this->schedule($a, ['next_due_on' => today()->addDays(3)->toDateString()]);
        $this->schedule($a, ['next_due_on' => today()->addDays(30)->toDateString()]);

        $props = $this->actingAs($this->manager)->get('/dashboard')->viewData('page')['props']['rental'];
        $this->assertSame(['overdue' => 1, 'due_soon' => 1, 'warranty' => 1], $props['maintenance']);

        $none = $this->actingAs($this->user('guard', [$this->b1]))->get('/dashboard')->viewData('page')['props']['rental'];
        $this->assertNull($none['maintenance']);
    }

    public function test_pages_need_the_asset_permissions(): void
    {
        $guard = $this->user('guard', [$this->b1]);

        $this->actingAs($guard)->get('/rental/assets')->assertForbidden();
        $this->actingAs($guard)->get('/rental/maintenance')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/rental/assets')->assertOk();
        $this->actingAs($this->caretaker)->get('/rental/assets/create')->assertForbidden();
        $this->actingAs($this->manager)->get('/rental/assets/create')->assertOk();
    }

    public function test_an_asset_can_be_updated_from_the_edit_form(): void
    {
        $asset = $this->asset($this->b1, ['department' => 'lift', 'specification' => 'Old spec']);

        $this->actingAs($this->manager)->put("/rental/assets/{$asset->id}", [
            'department' => 'security',
            'category' => 'cctv',
            'code' => 'CCTV-1',
            'brand' => 'Hikvision',
            'model' => 'DS-2',
            'serial_no' => 'SN-9',
            'specification' => 'Dome camera',
            'installed_on' => '2026-01-15',
            'warranty_until' => '2027-01-15',
            'status' => 'under_repair',
            'notes' => 'Lens replaced',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('rental_assets', [
            'id' => $asset->id,
            'department' => 'security',
            'name' => 'Security',
            'category' => 'cctv',
            'code' => 'CCTV-1',
            'specification' => 'Dome camera',
            'status' => 'under_repair',
        ]);

        $props = $this->actingAs($this->manager)->get('/rental/assets/create')->viewData('page')['props'];
        $this->assertNull($props['asset']);
        $this->assertContains('security', array_column($props['departments'], 'code'));
    }

    public function test_department_and_type_can_be_added_from_the_asset_form(): void
    {
        $this->actingAs($this->manager)->post('/rental/assets/departments', [
            'name' => 'Housekeeping',
            'name_bn' => 'হাউসকিপিং',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('core_master_items', [
            'type' => 'asset_department',
            'code' => 'housekeeping',
            'name' => 'Housekeeping',
        ]);

        $this->actingAs($this->manager)->post('/rental/assets/types', [
            'name' => 'Water heater',
            'code' => 'water_heater',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('core_master_items', [
            'type' => 'asset_category',
            'code' => 'water_heater',
            'name' => 'Water heater',
        ]);

        $this->actingAs($this->manager)->post('/rental/assets', [
            'building_id' => $this->b1->id,
            'department' => 'housekeeping',
            'category' => 'water_heater',
            'status' => 'active',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('rental_assets', [
            'building_id' => $this->b1->id,
            'department' => 'housekeeping',
            'category' => 'water_heater',
        ]);

        $this->actingAs($this->caretaker)->post('/rental/assets/departments', ['name' => 'Blocked'])->assertForbidden();
        $this->actingAs($this->caretaker)->post('/rental/assets/types', ['name' => 'Blocked'])->assertForbidden();

        $role = \Spatie\Permission\Models\Role::findByName('building_manager', 'web');
        $role->revokePermissionTo('rental.assets.add_department');
        $role->revokePermissionTo('rental.assets.add_type');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->manager->fresh())->post('/rental/assets/departments', ['name' => 'No button'])->assertForbidden();
        $this->actingAs($this->manager->fresh())->post('/rental/assets/types', ['name' => 'No button'])->assertForbidden();
    }

    public function test_service_vendor_can_be_added_from_the_asset_form(): void
    {
        $this->actingAs($this->manager)->post('/rental/assets/vendors', [
            'name' => 'Lift Care',
            'type' => 'service',
            'phone' => '01700000000',
        ])->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('created_vendor');

        $vendor = \Modules\Core\Models\Vendor::query()->where('name', 'Lift Care')->first();
        $this->assertNotNull($vendor);
        $this->assertSame('service', $vendor->type);
        $this->assertTrue($vendor->is_active);

        $props = $this->actingAs($this->manager)->get('/rental/assets/create')->viewData('page')['props'];
        $this->assertContains('Lift Care', array_column($props['vendors'], 'name'));

        $this->actingAs($this->manager)->post('/rental/assets', [
            'building_id' => $this->b1->id,
            'department' => 'lift',
            'category' => 'lift',
            'status' => 'active',
            'vendor_id' => $vendor->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('rental_assets', [
            'department' => 'lift',
            'vendor_id' => $vendor->id,
        ]);

        $this->actingAs($this->caretaker)->post('/rental/assets/vendors', ['name' => 'Blocked', 'type' => 'service'])->assertForbidden();

        $role = \Spatie\Permission\Models\Role::findByName('building_manager', 'web');
        $role->revokePermissionTo('rental.assets.add_vendor');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->manager->fresh())->post('/rental/assets/vendors', ['name' => 'No button', 'type' => 'service'])->assertForbidden();
    }

    public function test_purchase_price_approved_requisition_and_optional_staff_are_saved(): void
    {
        $store = \Modules\Core\Models\Store::create(['name' => 'B1 store', 'building_id' => $this->b1->id]);
        $approved = \Modules\Core\Models\PurchaseOrder::create([
            'po_no' => 'PR-APP-1', 'store_id' => $store->id, 'order_date' => '2026-01-10', 'status' => 'approved', 'total' => 15000,
        ]);
        $draft = \Modules\Core\Models\PurchaseOrder::create([
            'po_no' => 'PR-DRAFT-1', 'store_id' => $store->id, 'order_date' => '2026-01-11', 'status' => 'draft', 'total' => 900,
        ]);
        $member = \Modules\Core\Models\Staff::create([
            'code' => 'ST-100', 'name' => 'Karim', 'building_id' => $this->b1->id, 'joined_on' => '2025-01-01', 'is_active' => true,
        ]);

        $props = $this->actingAs($this->manager)->get('/rental/assets/create')->viewData('page')['props'];
        $this->assertSame(['PR-APP-1'], array_column($props['requisitions'], 'po_no'));
        $this->assertContains('ST-100', array_column($props['staff'], 'code'));

        $this->actingAs($this->manager)->post('/rental/assets', [
            'building_id' => $this->b1->id,
            'department' => 'electrical',
            'category' => 'electrical',
            'status' => 'active',
            'installed_on' => '2026-02-01',
            'purchase_price' => '12500.50',
            'purchase_order_id' => $approved->id,
            'staff_id' => $member->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('rental_assets', [
            'department' => 'electrical',
            'purchase_price' => '12500.50',
            'purchase_order_id' => $approved->id,
            'staff_id' => $member->id,
        ]);

        $this->actingAs($this->manager)->post('/rental/assets', [
            'building_id' => $this->b1->id,
            'department' => 'electrical',
            'category' => 'electrical',
            'status' => 'active',
            'purchase_order_id' => $draft->id,
        ])->assertSessionHasErrors('purchase_order_id');

        $this->actingAs($this->manager)->post('/rental/assets', [
            'building_id' => $this->b1->id,
            'department' => 'civil',
            'category' => 'other',
            'status' => 'active',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('rental_assets', [
            'department' => 'civil',
            'staff_id' => null,
            'purchase_order_id' => null,
        ]);
    }

    public function test_assets_can_be_exported_and_imported_from_excel(): void
    {
        $this->asset($this->b1, ['code' => 'EXP-1', 'department' => 'electrical', 'category' => 'lift', 'name' => 'Electrical']);

        $this->actingAs($this->manager)->get('/rental/assets')->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', true)->where('canExport', true));

        $export = $this->actingAs($this->manager)->get('/rental/assets/export')->assertOk();
        $export->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'asset-xlsx');
        file_put_contents($path, $export->getContent());
        $parsed = \Modules\Core\Support\XlsxReader::read($path);
        @unlink($path);
        $this->assertContains('building_code', $parsed['headers']);
        $this->assertContains('EXP-1', array_column(array_column($parsed['rows'], 'values'), 'code'));

        $book = (new \Modules\Core\Support\XlsxWriter)->table('Assets', array_keys(\Modules\Rental\Services\AssetExcelService::COLUMNS), [[
            'B1', 'plumbing', 'pump', 'IMP-1', 'Grundfos', '', 'SN-9', 'Basement', '2026-02-01', '4500', '', '2027-02-01', '', '', 'active', '',
        ]]);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('assets.xlsx', $book);

        $preview = $this->actingAs($this->manager)->post('/rental/assets/import/preview', ['file' => $file])->assertRedirect();
        $location = (string) $preview->headers->get('Location');
        $this->actingAs($this->manager)->get($location)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Import/Index')->where('type', 'assets')->where('preview.ok', 1)->where('preview.bad', 0));

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->actingAs($this->manager)->post('/rental/assets/import/commit', ['token' => $query['token']])->assertSessionHas('success');

        $this->assertDatabaseHas('rental_assets', [
            'building_id' => $this->b1->id,
            'code' => 'IMP-1',
            'department' => 'plumbing',
            'category' => 'pump',
            'purchase_price' => '4500.00',
        ]);

        $this->actingAs($this->caretaker)->get('/rental/assets/export')->assertOk();
        $this->actingAs($this->caretaker)->get('/rental/assets/import')->assertForbidden();
        $this->actingAs($this->otherManager)->get('/rental/assets/export')->assertOk();
    }

    public function test_asset_register_search_combines_fields_and_prints_a_pad_pdf(): void
    {
        $this->asset($this->b1, [
            'code' => 'GEN-1',
            'name' => 'Generator',
            'department' => 'generator',
            'category' => 'generator',
            'brand' => 'Perkins',
            'installed_on' => '2026-03-10',
            'purchase_price' => 88000,
            'status' => 'active',
        ]);
        $this->asset($this->b1, [
            'code' => 'LIFT-9',
            'name' => 'Lift',
            'department' => 'lift',
            'category' => 'lift',
            'installed_on' => '2025-01-05',
            'status' => 'under_repair',
        ]);
        $this->asset($this->b2, [
            'code' => 'GEN-2',
            'name' => 'Generator',
            'department' => 'generator',
            'category' => 'generator',
            'installed_on' => '2026-03-12',
            'status' => 'active',
        ]);

        $query = 'name=Perkins&department[]=generator&category[]=generator&status[]=active&purchased_from=2026-03-01&purchased_to=2026-03-31';
        $this->actingAs($this->manager)->getJson('/rental/assets/register?'.$query)->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.code', 'GEN-1')
            ->assertJsonMissing(['code' => 'GEN-2'])
            ->assertJsonMissing(['code' => 'LIFT-9']);

        $this->actingAs($this->manager)->getJson('/rental/assets/register?department[]=lift')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.code', 'LIFT-9');

        $pdf = $this->actingAs($this->manager)->get('/rental/assets/register/pdf?'.$query)->assertOk();
        $pdf->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('Elegant Properties', $pdf->getContent());
        $this->assertStringContainsString('GEN-1', $pdf->getContent());
        $this->assertStringNotContainsString('LIFT-9', $pdf->getContent());

        $this->actingAs($this->caretaker)->getJson('/rental/assets/register?name=Perkins')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($this->otherManager)->getJson('/rental/assets/register?name=Generator')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.code', 'GEN-2');
    }
}
