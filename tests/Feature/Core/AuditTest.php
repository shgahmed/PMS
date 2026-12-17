<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\AuditLog;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private Building $b1;

    private Building $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(['name' => 'Olivia Owner']), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $this->manager->buildings()->attach($this->b1->id);
        AuditLog::query()->delete();   // start from a clean trail
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function unit(Building $b, string $no = 'U1'): Unit
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);

        return Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => $no, 'status' => 'vacant']);
    }

    public function test_create_update_and_delete_are_written_with_who_and_what_changed(): void
    {
        $this->actingAs($this->owner);

        $unit = $this->unit($this->b1);
        $unit->update(['status' => 'occupied']);
        $unit->delete();

        $logs = AuditLog::orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('event')->all());
        $this->assertSame([$this->owner->id], $logs->pluck('user_id')->unique()->all());
        $this->assertSame($this->b1->id, $logs[0]->building_id);
        $this->assertSame('U1', $logs[0]->subject_label);
        $this->assertSame($unit->id, $logs[0]->subject_id);
        $this->assertSame(Unit::class, $logs[0]->subject_type);

        $this->assertSame(['status' => 'vacant'], $logs[1]->old_values);
        $this->assertSame(['status' => 'occupied'], $logs[1]->new_values);
        $this->assertSame('occupied', $logs[2]->old_values['status']);
    }

    public function test_noise_and_secrets_are_not_logged(): void
    {
        $this->actingAs($this->owner);
        $unit = $this->unit($this->b1);
        AuditLog::query()->delete();

        $unit->touch();                                                  // only updated_at moves
        $this->assertSame(0, AuditLog::count());

        $this->manager->update(['password' => 'new-secret-123']);
        $this->assertSame(0, AuditLog::count());                        // a password change alone leaves no trace of the secret

        $this->manager->update(['password' => 'another-secret-456', 'name' => 'Renamed']);
        $log = AuditLog::firstOrFail();
        $this->assertSame(User::class, $log->subject_type);
        $this->assertNull($log->new_values['password'] ?? null);
        $this->assertStringNotContainsString('new-secret-123', json_encode($log->toArray()));

        AuditLog::query()->delete();
        $this->manager->forceFill(['last_login_at' => now()])->save();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_work_done_by_the_scheduler_is_attributed_to_the_system(): void
    {
        $unit = $this->unit($this->b1);   // no one is logged in (console)

        $log = AuditLog::firstOrFail();
        $this->assertNull($log->user_id);
        $this->assertSame('system', $log->actor);
        $this->assertSame($unit->id, $log->subject_id);
    }

    public function test_a_lease_change_is_traced_to_its_building(): void
    {
        $this->actingAs($this->manager);
        $unit = $this->unit($this->b1);
        $tenant = Tenant::create(['name' => 'Karim', 'phone' => '01700000001', 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => 'LS-1', 'building_id' => $this->b1->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->toDateString(), 'end_date' => today()->addYear()->toDateString(), 'rent' => 10000, 'due_day' => 5, 'status' => 'draft',
        ]);
        $lease->update(['rent' => 11000]);

        $log = AuditLog::where('subject_type', Lease::class)->where('event', 'updated')->firstOrFail();
        $this->assertSame($this->b1->id, $log->building_id);
        $this->assertSame('LS-1', $log->subject_label);
        $this->assertEquals(10000, $log->old_values['rent']);
        $this->assertEquals(11000, $log->new_values['rent']);
    }

    public function test_the_page_is_for_people_with_audit_view_and_is_scoped_to_buildings(): void
    {
        $this->actingAs($this->owner);
        $this->unit($this->b1, 'IN-B1');
        $this->unit($this->b2, 'IN-B2');
        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $accountant->buildings()->attach($this->b1->id);

        $labels = fn ($user, $q = '') => collect($this->actingAs($user)->get('/audit'.$q)->assertOk()->viewData('page')['props']['logs']['data'])->pluck('label')->all();

        $this->assertContains('IN-B1', $labels($this->owner));
        $this->assertContains('IN-B2', $labels($this->owner));
        $this->assertSame(['IN-B1'], array_values(array_filter($labels($accountant), fn ($l) => str_starts_with((string) $l, 'IN-'))));

        $this->actingAs($caretaker)->get('/audit')->assertForbidden();
        $this->actingAs($this->manager)->get('/audit')->assertForbidden();
    }

    public function test_filters(): void
    {
        $this->actingAs($this->owner);
        $unit = $this->unit($this->b1, 'F-1');
        $unit->update(['status' => 'occupied']);
        $this->unit($this->b2, 'F-2');

        $rows = fn ($q) => collect($this->actingAs($this->owner)->get('/audit?'.$q)->assertOk()->viewData('page')['props']['logs']['data']);

        $this->assertSame(['updated'], $rows('event=updated')->pluck('event')->all());
        $this->assertSame(['F-2'], $rows('type=Unit&building_id='.$this->b2->id)->pluck('label')->all());
        $this->assertCount(2, $rows('search=F-1'));                                   // created + updated
        $this->assertCount(1, $rows('search='.$this->b2->id.'&type=Unit&building_id='.$this->b2->id));   // by id
        $this->assertSame(0, $rows('from='.today()->addDay()->toDateString())->count());
        $this->assertSame($this->owner->name, $rows('user_id='.$this->owner->id)->first()['who']);
    }
}
