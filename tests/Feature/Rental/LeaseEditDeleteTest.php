<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Models\UserPermissionOverride;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\LeaseService;
use Tests\TestCase;

class LeaseEditDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'Tower',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->tenant = Tenant::create(['name' => 'Rahim', 'phone' => '01710000001', 'type' => 'family']);
        $this->actingAs($this->owner);
    }

    private function unit(): Unit
    {
        $floor = Floor::firstOrCreate(['building_id' => $this->building->id, 'level_no' => 1], ['name' => '1st']);

        return Unit::create(['building_id' => $this->building->id, 'floor_id' => $floor->id, 'unit_no' => 'U'.++$this->seq, 'status' => 'vacant']);
    }

    private function data(array $over = []): array
    {
        return $over + [
            'tenant_id' => $this->tenant->id,
            'start_date' => today()->subMonths(2)->startOfMonth()->toDateString(),
            'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'service_charge' => 500, 'advance_amount' => 0, 'advance_adjust_rule' => 'refund_on_exit',
            'increment_pct' => 0, 'increment_cycle_months' => 12, 'due_day' => 5, 'grace_days' => 0,
            'notice_period_days' => 60, 'status' => 'active', 'return_to' => 'create',
        ];
    }

    private function lease(array $over = []): Lease
    {
        $this->post('/rental/leases', $this->data($over + ['unit_id' => $this->unit()->id]))->assertRedirect('/rental/leases/create');

        return Lease::query()->latest('id')->firstOrFail();
    }

    private function edit(Lease $l, array $over = [])
    {
        return $this->put("/rental/leases/{$l->id}", $this->data($over + ['unit_id' => $l->unit_id]));
    }

    private function remove(Lease $l)
    {
        return $this->from('/rental/leases/create')->delete("/rental/leases/{$l->id}", ['return_to' => 'create']);
    }

    public function test_fresh_lease_is_listed_edited_and_deleted(): void
    {
        $lease = $this->lease();
        $row = $this->get('/rental/leases/create')->assertOk()->inertiaProps('saved.0');
        $this->assertSame([$lease->lease_no, 'Rahim', true, true], [$row['lease_no'], $row['tenant'], $row['editable'], $row['parties_editable']]);

        $other = $this->unit();
        $this->edit($lease, ['unit_id' => $other->id, 'rent' => 12000, 'increment_pct' => 5, 'increment_cycle_months' => 1, 'doc_url' => 'https://x.test/a'])
            ->assertRedirect('/rental/leases/create');
        $old = Unit::find($lease->unit_id);
        $lease->refresh();
        $this->assertSame(['vacant', 'occupied'], [$old->status, $other->fresh()->status]);
        $this->assertSame('12000.00', $lease->rent);
        $this->assertSame(0, $lease->rentChanges()->count());
        $this->assertSame('https://x.test/a', $lease->doc_url);
        $this->assertTrue($lease->next_increment_date->gt(today()));

        $taken = $this->lease();
        $this->edit($lease, ['unit_id' => $taken->unit_id])->assertSessionHasErrors('unit_id');

        $this->remove($lease)->assertRedirect('/rental/leases/create')->assertSessionHas('success');
        $this->assertNull($lease->fresh());
        $this->assertSame('vacant', $other->fresh()->status);

        $draft = $this->lease(['status' => 'draft']);
        $this->edit($draft)->assertRedirect('/rental/leases/create');
        $this->assertSame(['active', 'occupied'], [$draft->fresh()->status, $draft->unit->status]);
    }

    public function test_billed_lease_keeps_its_history(): void
    {
        $lease = $this->lease();
        $billing = app(BillingService::class);
        $bill = $billing->issue($billing->generateForLease($lease, today()->subMonth()->format('Y-m'), $this->owner));

        $this->assertFalse($this->get('/rental/leases/create')->inertiaProps('saved.0.parties_editable'));
        $this->edit($lease, ['unit_id' => $this->unit()->id])->assertSessionHasErrors('unit_id');
        $this->edit($lease, ['end_date' => $lease->start_date->copy()->addDays(5)->toDateString()])->assertSessionHasErrors('end_date');

        $this->edit($lease, ['rent' => 15000, 'due_day' => 9])->assertRedirect('/rental/leases/create');
        $lease->refresh();
        $this->assertSame(['15000.00', 9], [$lease->rent, (int) $lease->due_day]);
        $this->assertSame(10000.0, (float) $lease->rentOn($lease->start_date));
        $this->assertSame(15000.0, (float) $lease->rentOn(today()->startOfMonth()));
        $this->assertSame($bill->total, $bill->fresh()->total);

        $this->remove($lease)->assertRedirect('/rental/leases/create')->assertSessionHas('error');
        $this->assertNotNull($lease->fresh());

        app(LeaseService::class)->terminate($lease, today(), null);
        $this->assertFalse($this->get('/rental/leases/create')->inertiaProps('saved.0.editable'));
        $this->edit($lease)->assertSessionHasErrors('status');
    }

    public function test_deleting_a_renewal_restores_the_earlier_lease(): void
    {
        $parent = $this->lease(['advance_amount' => 20000, 'advance_received' => true]);
        $this->remove($parent)->assertSessionHas('error');

        $child = $this->lease(['parent_lease_id' => $parent->id, 'start_date' => today()->toDateString()]);
        $this->assertSame('renewed', $parent->fresh()->status);
        $this->remove($parent)->assertSessionHas('error');

        $this->remove($child)->assertSessionHas('success');
        $parent->refresh();
        $this->assertSame('active', $parent->status);
        $this->assertSame(2000000, $parent->depositBalanceCents());
        $this->assertSame('occupied', $parent->unit->status);
    }

    public function test_edit_and_delete_follow_button_permissions(): void
    {
        $lease = $this->lease();
        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $manager->givePermissionTo(['rental.leases.view', 'rental.leases.manage']);
        $manager->buildings()->attach($this->building->id);
        foreach (['rental.leases.change_rent', 'rental.leases.delete'] as $p) {
            $manager->permissionOverrides()->create(['permission' => $p, 'effect' => UserPermissionOverride::DENY]);
        }

        $this->actingAs($manager->fresh());
        $this->edit($lease, ['rent' => 1])->assertSessionHasErrors('rent');
        $this->edit($lease, ['due_day' => 7])->assertRedirect('/rental/leases/create');
        $this->remove($lease)->assertForbidden();
    }
}
