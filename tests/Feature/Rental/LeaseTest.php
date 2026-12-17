<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class LeaseTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private Unit $unit;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $floor = Floor::create(['building_id' => $this->building->id, 'level_no' => 1, 'name' => '1st']);
        $this->unit = Unit::create(['building_id' => $this->building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1', 'base_rent' => 12000, 'status' => 'vacant']);
        $this->tenant = Tenant::create(['name' => 'Karim', 'phone' => '01700000000', 'type' => 'family']);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'unit_id' => $this->unit->id, 'tenant_id' => $this->tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'rent' => 12000, 'service_charge' => 1000, 'advance_amount' => 24000, 'advance_received' => true,
            'advance_adjust_rule' => 'refund_on_exit', 'increment_pct' => 5, 'increment_cycle_months' => 12,
            'due_day' => 5, 'grace_days' => 3, 'notice_period_days' => 60,
            'late_fee_type' => 'flat', 'late_fee_value' => 200, 'status' => 'active',
        ], $override);
    }

    public function test_active_lease_occupies_unit_and_records_advance(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload())->assertRedirect();

        $lease = Lease::firstOrFail();
        $this->assertMatchesRegularExpression('/^LS-\d{4}-0001$/', $lease->lease_no);
        $this->assertSame('occupied', $this->unit->fresh()->status);
        $this->assertSame(2400000, $lease->depositBalanceCents());
        $this->assertSame('flat', $lease->late_fee_rule['type']);
        $this->assertEquals(200, $lease->late_fee_rule['value']);
        $this->assertSame('2027-01-01', $lease->next_increment_date->toDateString());
    }

    public function test_unit_cannot_be_leased_twice_and_blacklisted_tenants_are_refused(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload())->assertRedirect();
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload())->assertSessionHasErrors('unit_id');

        $bad = Tenant::create(['name' => 'Bad', 'phone' => '01800000000', 'type' => 'family', 'blacklisted' => true]);
        $other = Unit::create(['building_id' => $this->building->id, 'floor_id' => $this->unit->floor_id, 'unit_no' => 'A2', 'status' => 'vacant']);
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload(['unit_id' => $other->id, 'tenant_id' => $bad->id]))
            ->assertSessionHasErrors('tenant_id');
    }

    public function test_draft_does_not_occupy_until_activated(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload(['status' => 'draft']));
        $lease = Lease::firstOrFail();
        $this->assertSame('vacant', $this->unit->fresh()->status);

        $this->actingAs($this->owner)->post("/rental/leases/{$lease->id}/activate")->assertRedirect();
        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame('occupied', $this->unit->fresh()->status);
    }

    public function test_terminate_vacates_the_unit(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload());
        $lease = Lease::firstOrFail();

        $this->actingAs($this->owner)->post("/rental/leases/{$lease->id}/terminate", [
            'terminated_at' => now()->toDateString(), 'termination_reason' => 'Moved abroad',
        ])->assertRedirect();

        $this->assertSame('terminated', $lease->fresh()->status);
        $unit = $this->unit->fresh();
        $this->assertSame('vacant', $unit->status);
        $this->assertSame(now()->toDateString(), $unit->vacant_since->toDateString());
        $this->assertNotNull($this->tenant->fresh()); // tenant can now be deleted
    }

    public function test_renewal_chains_leases_and_carries_deposit(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload());
        $old = Lease::firstOrFail();

        $this->actingAs($this->owner)->post('/rental/leases', $this->payload([
            'parent_lease_id' => $old->id, 'unit_id' => null, 'tenant_id' => null,
            'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'rent' => 13000,
            'advance_received' => false,
        ]))->assertRedirect();

        $new = Lease::where('parent_lease_id', $old->id)->firstOrFail();
        $this->assertSame('renewed', $old->fresh()->status);
        $this->assertSame('active', $new->status);
        $this->assertSame('occupied', $this->unit->fresh()->status);
        $this->assertSame(0, $old->fresh()->depositBalanceCents());
        $this->assertSame(2400000, $new->depositBalanceCents());
    }

    public function test_deposit_refund_cannot_exceed_balance(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload());
        $lease = Lease::firstOrFail();

        $this->actingAs($this->owner)->post("/rental/leases/{$lease->id}/deposits", [
            'type' => 'refunded', 'amount' => 30000, 'date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');

        $this->actingAs($this->owner)->post("/rental/leases/{$lease->id}/deposits", [
            'type' => 'refunded', 'amount' => 10000.50, 'date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1399950, $lease->depositBalanceCents());
    }

    public function test_leased_unit_status_and_tenant_are_protected(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload());

        $this->actingAs($this->owner)->put("/rental/units/{$this->unit->id}", [
            'building_id' => $this->building->id, 'floor_id' => $this->unit->floor_id, 'unit_no' => 'A1', 'type' => 'flat',
            'base_rent' => 12000, 'service_charge' => 0, 'furnishing' => 'unfurnished', 'status' => 'vacant',
        ])->assertSessionHasErrors('status');

        $this->actingAs($this->owner)->delete("/rental/tenants/{$this->tenant->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($this->tenant);
    }

    public function test_expire_command_marks_overdue_leases_but_keeps_unit_occupied(): void
    {
        $this->actingAs($this->owner)->post('/rental/leases', $this->payload(['start_date' => '2024-01-01', 'end_date' => '2024-12-31']));

        $this->artisan('rental:expire-leases')->assertSuccessful();

        $this->assertSame('expired', Lease::firstOrFail()->status);
        $this->assertSame('occupied', $this->unit->fresh()->status);
    }

    public function test_caretaker_can_view_but_not_create_leases(): void
    {
        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->building->id);

        $this->actingAs($caretaker)->get('/rental/leases')->assertOk();
        $this->actingAs($caretaker)->post('/rental/leases', $this->payload())->assertForbidden();
    }
}
