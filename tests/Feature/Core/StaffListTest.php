<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Tests\TestCase;

class StaffListTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id,
            'code' => 'B1',
            'name' => 'AJ Heights',
            'type' => 'residential',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
        ]);
        $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $this->manager->buildings()->attach($this->building->id);
        $this->caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $this->caretaker->buildings()->attach($this->building->id);
    }

    public function test_staff_create_lists_saved_staff_filters_columns_and_prints_a_pad_pdf(): void
    {
        $this->actingAs($this->owner)->post('/staff', [
            'name' => 'Rahim Guard',
            'department' => 'security',
            'designation' => 'guard',
            'building_id' => $this->building->id,
            'joined_on' => '2026-01-01',
            'is_active' => true,
            'phone' => '01711111111',
            'nid' => '111',
            'salary_type' => 'monthly',
            'base_salary' => 12000,
            'pay_method' => 'cash',
        ])->assertRedirect(route('core.staff.create'));
        $this->actingAs($this->owner)->post('/staff', [
            'name' => 'Karim Cleaner',
            'department' => 'housekeeping',
            'designation' => 'cleaner',
            'building_id' => $this->building->id,
            'joined_on' => '2026-02-01',
            'is_active' => true,
            'phone' => '01822222222',
            'nid' => '222',
            'salary_type' => 'monthly',
            'base_salary' => 9000,
            'pay_method' => 'cash',
        ])->assertRedirect(route('core.staff.create'));
        $this->actingAs($this->owner)->post('/staff', [
            'name' => 'New Guard',
            'department' => 'security',
            'designation' => 'guard',
            'building_id' => $this->building->id,
            'joined_on' => '2026-03-01',
            'is_active' => true,
            'phone' => '01933333333',
            'nid' => '333',
            'salary_type' => 'monthly',
            'base_salary' => 11000,
            'pay_method' => 'cash',
        ])->assertRedirect(route('core.staff.create'));

        $page = $this->actingAs($this->owner)->get('/staff/create')->assertOk()->viewData('page');
        $this->assertSame('Core/Staff/Form', $page['component']);
        $this->assertSame('EMP-0004', $page['props']['nextStaffId']);
        $this->assertNotEmpty($page['props']['departments']);
        $names = collect($page['props']['savedStaff'])->pluck('name');
        $this->assertTrue($names->contains('Rahim Guard'));
        $this->assertTrue($names->contains('Karim Cleaner'));
        $this->assertTrue($names->contains('New Guard'));
        $this->assertTrue($page['props']['canImport']);
        $this->assertTrue($page['props']['canExport']);

        $pdf = $this->actingAs($this->owner)->get('/staff/list/pdf?name=Rahim&designation=guard')->assertOk();
        $pdf->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('Elegant Properties', $pdf->getContent());
        $this->assertStringContainsString('EMP-0001', $pdf->getContent());
        $this->assertStringNotContainsString('EMP-0002', $pdf->getContent());
        $this->assertStringContainsString('Saved staff', $pdf->getContent());

        $this->actingAs($this->manager)->get('/staff/list/pdf?phone=0171')->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->caretaker)->get('/staff/create')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/staff/list/pdf')->assertForbidden();
    }

    public function test_saved_staff_list_can_be_exported_and_imported_from_excel(): void
    {
        $this->actingAs($this->owner)->post('/staff', [
            'name' => 'Rahim Guard',
            'department' => 'security',
            'designation' => 'guard',
            'building_id' => $this->building->id,
            'joined_on' => '2026-01-01',
            'is_active' => true,
            'phone' => '01711111111',
            'salary_type' => 'monthly',
            'base_salary' => 12000,
            'pay_method' => 'cash',
        ])->assertRedirect(route('core.staff.create'));
        $this->actingAs($this->owner)->post('/staff', [
            'name' => 'Karim Cleaner',
            'department' => 'housekeeping',
            'designation' => 'cleaner',
            'building_id' => $this->building->id,
            'joined_on' => '2026-02-01',
            'is_active' => true,
            'salary_type' => 'monthly',
            'base_salary' => 9000,
            'pay_method' => 'cash',
        ])->assertRedirect(route('core.staff.create'));

        $export = $this->actingAs($this->owner)->get('/staff/export?name=Rahim')->assertOk();
        $export->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'staff-xlsx');
        file_put_contents($path, $export->getContent());
        $parsed = \Modules\Core\Support\XlsxReader::read($path);
        @unlink($path);
        $this->assertContains('code', $parsed['headers']);
        $this->assertContains('base_salary', $parsed['headers']);
        $codes = array_column(array_column($parsed['rows'], 'values'), 'code');
        $this->assertContains('EMP-0001', $codes);
        $this->assertNotContains('EMP-0002', $codes);

        $book = (new \Modules\Core\Support\XlsxWriter)->table('Staff', array_keys(\Modules\Core\Services\StaffExcelService::COLUMNS), [[
            'EMP-0099', 'Imported Guard', 'security', 'guard', 'B1', '01900000000', '', '2026-04-01', '', '1', 'monthly', '13000', '500', '200', 'cash', '', '', '', '',
        ], [
            'EMP-0001', 'Rahim Guard', 'security', 'guard', 'B1', '01711111111', '', '2026-01-01', '', '1', 'monthly', '12000', '0', '0', 'cash', '', '', '', '',
        ]]);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('staff.xlsx', $book);

        $preview = $this->actingAs($this->owner)->post('/staff/import/preview', ['file' => $file])->assertRedirect();
        $location = (string) $preview->headers->get('Location');
        $this->actingAs($this->owner)->get($location)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Import/Index')->where('type', 'staff')->where('preview.ok', 1)->where('preview.bad', 1));

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->actingAs($this->owner)->post('/staff/import/commit', ['token' => $query['token']])->assertSessionHas('success');

        $this->assertDatabaseHas('core_staff', [
            'code' => 'EMP-0099',
            'name' => 'Imported Guard',
            'department' => 'security',
            'designation' => 'guard',
            'building_id' => $this->building->id,
            'base_salary' => '13000.00',
            'pay_adjustment' => '500.00',
            'pay_deduction' => '200.00',
        ]);
        $this->assertSame(1, \Modules\Core\Models\Staff::query()->where('code', 'EMP-0001')->count());

        $this->actingAs($this->manager)->get('/staff/export')->assertOk();
        $this->actingAs($this->caretaker)->get('/staff/export')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/staff/import')->assertForbidden();
    }
}
