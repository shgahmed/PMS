<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAttendance;
use Tests\TestCase;

class SelfAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private Building $b1;

    private Building $b2;

    private User $guardUser;

    private Staff $guard;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        config(['cpms.attendance.late_after' => '10:00', 'cpms.attendance.selfie_required' => true]);

        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->guardUser = tap(User::factory()->create(), fn ($u) => $u->assignRole('guard'));
        $this->guardUser->buildings()->attach($this->b1->id);
        $this->guard = Staff::create([
            'code' => 'EMP-1', 'name' => 'Karim', 'designation' => 'guard', 'building_id' => $this->b1->id, 'user_id' => $this->guardUser->id,
            'joined_on' => '2020-01-01', 'is_active' => true, 'salary_type' => 'monthly', 'base_salary' => 9000, 'pay_method' => 'cash',
        ]);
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

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse(today()->toDateString().' '.$time));
    }

    private function selfie(): UploadedFile
    {
        return UploadedFile::fake()->image('me.jpg', 200, 200);
    }

    public function test_checking_in_on_time_is_present_and_keeps_the_proof(): void
    {
        $this->at('08:30');

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie(), 'lat' => 23.7808875, 'lng' => 90.4161712])
            ->assertSessionHasNoErrors();

        $row = StaffAttendance::where('staff_id', $this->guard->id)->firstOrFail();
        $this->assertSame('present', $row->status);
        $this->assertSame('self', $row->source);
        $this->assertSame('08:30:00', $row->check_in);
        $this->assertEqualsWithDelta(23.7808875, (float) $row->in_lat, 0.000001);
        Storage::disk('local')->assertExists($row->in_photo);
    }

    public function test_after_the_cut_off_it_is_late(): void
    {
        $this->at('10:45');

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()])->assertSessionHasNoErrors();

        $this->assertSame('late', StaffAttendance::where('staff_id', $this->guard->id)->value('status'));
    }

    public function test_selfie_is_required_unless_switched_off(): void
    {
        $this->at('09:00');

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'))->assertSessionHasErrors('photo');
        $this->assertSame(0, StaffAttendance::count());

        config(['cpms.attendance.selfie_required' => false]);
        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'))->assertSessionHasNoErrors();
        $this->assertSame(1, StaffAttendance::count());
    }

    public function test_only_images_are_accepted(): void
    {
        $this->at('09:00');

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo');
    }

    public function test_cannot_check_in_twice(): void
    {
        $this->at('09:00');
        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()])->assertSessionHasNoErrors();

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()])->assertSessionHasErrors('status');
        $this->assertSame(1, StaffAttendance::count());
    }

    public function test_a_day_the_manager_settled_is_not_overwritten(): void
    {
        $this->at('09:00');
        StaffAttendance::create(['staff_id' => $this->guard->id, 'date' => today()->toDateString(), 'status' => 'leave']);

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()])->assertSessionHasErrors('status');

        $this->assertSame('leave', StaffAttendance::first()->status);
    }

    public function test_a_row_ticked_by_the_manager_keeps_its_status_and_gets_the_proof(): void
    {
        $this->at('11:00');
        StaffAttendance::create(['staff_id' => $this->guard->id, 'date' => today()->toDateString(), 'status' => 'half_day']);

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()])->assertSessionHasNoErrors();

        $row = StaffAttendance::first();
        $this->assertSame(1, StaffAttendance::count());
        $this->assertSame('half_day', $row->status);
        $this->assertSame('self', $row->source);
        $this->assertNotNull($row->in_photo);
    }

    public function test_check_out_needs_a_check_in_and_happens_once(): void
    {
        $this->at('09:00');
        $this->actingAs($this->guardUser)->post(route('core.my-attendance.out'), ['photo' => $this->selfie()])->assertSessionHasErrors('status');

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()]);
        $this->at('18:05');
        $this->actingAs($this->guardUser)->post(route('core.my-attendance.out'), ['photo' => $this->selfie()])->assertSessionHasNoErrors();

        $row = StaffAttendance::first();
        $this->assertSame('18:05:00', $row->check_out);
        $this->assertNotNull($row->out_photo);

        $this->actingAs($this->guardUser)->post(route('core.my-attendance.out'), ['photo' => $this->selfie()])->assertSessionHasErrors('status');
    }

    public function test_a_login_not_linked_to_staff_cannot_mark_but_sees_a_hint(): void
    {
        $other = tap(User::factory()->create(), fn ($u) => $u->assignRole('guard'));

        $this->actingAs($other)->get(route('core.my-attendance'))->assertOk()->assertInertia(fn ($p) => $p->where('staff', null));
        $this->actingAs($other)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()])->assertForbidden();
    }

    public function test_someone_who_left_cannot_mark(): void
    {
        $this->guard->update(['is_active' => false]);

        $this->actingAs($this->guardUser)->get(route('core.my-attendance'))->assertOk()->assertInertia(fn ($p) => $p->where('staff', null));
    }

    public function test_the_page_needs_the_permission(): void
    {
        $accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));

        $this->actingAs($accountant)->get(route('core.my-attendance'))->assertForbidden();
        $this->actingAs($this->guardUser)->get(route('core.my-attendance'))->assertOk();
    }

    public function test_the_selfie_is_visible_only_to_the_person_and_to_the_manager_of_that_building(): void
    {
        $this->at('09:00');
        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie()]);
        $row = StaffAttendance::first();
        $url = route('core.staff.attendance.photo', [$row->id, 'in']);

        $this->actingAs($this->guardUser)->get($url)->assertOk();

        $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->actingAs($owner)->get($url)->assertOk();

        $mine = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $mine->buildings()->attach($this->b1->id);
        $this->actingAs($mine)->get($url)->assertOk();

        $other = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $other->buildings()->attach($this->b2->id);
        $this->actingAs($other)->get($url)->assertForbidden();

        $colleagueUser = tap(User::factory()->create(), fn ($u) => $u->assignRole('guard'));
        $this->actingAs($colleagueUser)->get($url)->assertForbidden();

        $this->actingAs($owner)->get(route('core.staff.attendance.photo', [$row->id, 'out']))->assertNotFound();
    }

    public function test_the_manager_sheet_shows_the_proof(): void
    {
        $this->at('09:00');
        $this->actingAs($this->guardUser)->post(route('core.my-attendance.in'), ['photo' => $this->selfie(), 'lat' => 23.5, 'lng' => 90.5]);

        $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->actingAs($owner)->get(route('core.staff.attendance', ['building_id' => $this->b1->id, 'date' => today()->toDateString()]))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('rows.0.source', 'self')->where('rows.0.in_photo', true)->where('rows.0.in_lat', 23.5));
    }
}
