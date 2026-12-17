<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorContract;
use Tests\TestCase;

class VendorContractTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $other;

    private Building $b1;

    private Building $b2;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $this->accountant->buildings()->attach($this->b1->id);
        $this->other = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $this->other->buildings()->attach($this->b2->id);
        $this->vendor = Vendor::create(['name' => 'Otis', 'type' => 'amc', 'is_active' => true]);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function contract(array $attrs = []): VendorContract
    {
        return VendorContract::create($attrs + [
            'vendor_id' => $this->vendor->id, 'building_id' => $this->b1->id, 'type' => 'amc', 'title' => 'Lift AMC',
            'start_on' => today()->subMonths(6)->toDateString(), 'end_on' => today()->addMonths(6)->toDateString(),
            'billing_cycle' => 'yearly', 'remind_days' => 30, 'status' => 'active',
        ]);
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'vendor_id' => $this->vendor->id, 'building_id' => $this->b1->id, 'type' => 'amc', 'title' => 'Generator AMC',
            'start_on' => today()->toDateString(), 'end_on' => today()->addYear()->toDateString(),
            'amount' => 24000, 'billing_cycle' => 'yearly', 'remind_days' => 45,
        ];
    }

    public function test_state_follows_the_end_date_and_reminder_window(): void
    {
        $this->assertSame('active', $this->contract()->state());
        $this->assertSame('active', $this->contract(['end_on' => null])->state());
        $this->assertSame('expiring', $this->contract(['end_on' => today()->addDays(30)->toDateString()])->state());   // edge of window
        $this->assertSame('active', $this->contract(['end_on' => today()->addDays(31)->toDateString()])->state());
        $this->assertSame('expiring', $this->contract(['end_on' => today()->toDateString()])->state());                  // last day still counts
        $this->assertSame('expired', $this->contract(['end_on' => today()->subDay()->toDateString()])->state());
        $this->assertSame('terminated', $this->contract(['end_on' => today()->subDay()->toDateString(), 'status' => 'terminated'])->state());
    }

    public function test_create_with_file_and_download(): void
    {
        $this->actingAs($this->accountant)->post('/contracts', $this->payload(['file' => UploadedFile::fake()->create('amc.pdf', 200, 'application/pdf')]))
            ->assertSessionHasNoErrors();

        $c = VendorContract::firstOrFail();
        $this->assertSame('active', $c->status);
        Storage::disk('local')->assertExists($c->file_path);

        $this->actingAs($this->accountant)->get("/contracts/{$c->id}/file")->assertOk();
        $this->actingAs($this->other)->get("/contracts/{$c->id}/file")->assertForbidden();
    }

    public function test_end_date_cannot_precede_start_and_file_type_is_checked(): void
    {
        $this->actingAs($this->accountant)->post('/contracts', $this->payload(['end_on' => today()->subDay()->toDateString()]))->assertSessionHasErrors('end_on');
        $this->actingAs($this->accountant)->post('/contracts', $this->payload(['file' => UploadedFile::fake()->create('x.exe', 10)]))->assertSessionHasErrors('file');
        $this->assertSame(0, VendorContract::count());
    }

    public function test_building_scope_and_head_office_rules(): void
    {
        $this->actingAs($this->accountant)->post('/contracts', $this->payload(['building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->accountant)->post('/contracts', $this->payload(['building_id' => null]))->assertForbidden();   // head office = owner / GM
        $this->actingAs($this->owner)->post('/contracts', $this->payload(['building_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull(VendorContract::firstOrFail()->building_id);
    }

    public function test_the_list_shows_only_visible_contracts_and_the_right_views(): void
    {
        $this->contract(['title' => 'Running']);
        $this->contract(['title' => 'Soon', 'end_on' => today()->addDays(10)->toDateString()]);
        $this->contract(['title' => 'Gone', 'end_on' => today()->subDays(5)->toDateString()]);
        $this->contract(['title' => 'Ended', 'status' => 'terminated']);
        $this->contract(['title' => 'Elsewhere', 'building_id' => $this->b2->id]);
        $this->contract(['title' => 'Head office', 'building_id' => null]);

        $titles = fn (string $q, User $u) => collect($this->actingAs($u)->get("/contracts{$q}")->assertOk()->viewData('page')['props']['contracts'])->pluck('title')->sort()->values()->all();

        $this->assertSame(['Running', 'Soon'], $titles('', $this->accountant));
        $this->assertSame(['Gone', 'Soon'], $titles('?view=attention', $this->accountant));
        $this->assertSame(['Ended'], $titles('?view=ended', $this->accountant));
        $this->assertSame(['Ended', 'Gone', 'Running', 'Soon'], $titles('?view=all', $this->accountant));   // not Elsewhere, not Head office
        $this->assertContains('Head office', $titles('?view=all', $this->owner));
        $this->assertSame(['Elsewhere'], $titles('', $this->other));
    }

    public function test_update_end_reactivate_and_delete(): void
    {
        $c = $this->contract();
        $c->update(['file_path' => 'contracts/1/old.pdf']);
        Storage::disk('local')->put('contracts/1/old.pdf', 'x');

        $this->actingAs($this->accountant)->put("/contracts/{$c->id}", $this->payload(['title' => 'Renamed', 'remove_file' => true]))->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame('Renamed', $c->title);
        $this->assertNull($c->file_path);
        Storage::disk('local')->assertMissing('contracts/1/old.pdf');

        $this->actingAs($this->accountant)->post("/contracts/{$c->id}/terminate");
        $this->assertSame('terminated', $c->fresh()->status);
        $this->actingAs($this->accountant)->post("/contracts/{$c->id}/reactivate");
        $this->assertSame('active', $c->fresh()->status);

        $this->actingAs($this->other)->put("/contracts/{$c->id}", $this->payload(['building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->other)->delete("/contracts/{$c->id}")->assertForbidden();

        $this->actingAs($this->accountant)->delete("/contracts/{$c->id}");
        $this->assertNull(VendorContract::find($c->id));
    }

    public function test_replacing_the_file_removes_the_old_one(): void
    {
        $this->actingAs($this->accountant)->post('/contracts', $this->payload(['file' => UploadedFile::fake()->create('a.pdf', 10)]));
        $c = VendorContract::firstOrFail();
        $old = $c->file_path;

        $this->actingAs($this->accountant)->put("/contracts/{$c->id}", $this->payload(['file' => UploadedFile::fake()->create('b.pdf', 10)]))->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($c->fresh()->file_path);
    }

    public function test_dashboard_counts_contracts_needing_attention(): void
    {
        $this->contract(['end_on' => today()->subDay()->toDateString()]);
        $this->contract(['end_on' => today()->addDays(5)->toDateString()]);
        $this->contract(['end_on' => today()->addDays(5)->toDateString(), 'status' => 'terminated']);
        $this->contract(['end_on' => today()->addDays(5)->toDateString(), 'building_id' => $this->b2->id]);

        $props = $this->actingAs($this->accountant)->get('/dashboard')->viewData('page')['props']['rental'];
        $this->assertSame(['expired' => 1, 'expiring' => 1], $props['contracts']);

        $guard = tap(User::factory()->create(), fn ($u) => $u->assignRole('guard'));
        $this->assertNull($this->actingAs($guard)->get('/dashboard')->viewData('page')['props']['rental']['contracts']);
    }

    public function test_only_vendor_managers_can_open_the_pages(): void
    {
        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));

        $this->actingAs($caretaker)->get('/contracts')->assertForbidden();
        $this->actingAs($this->accountant)->get('/contracts')->assertOk();
        $this->actingAs($this->accountant)->get('/contracts/create')->assertOk();
    }
}
