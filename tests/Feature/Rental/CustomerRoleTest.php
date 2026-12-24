<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Notice;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Tests\TestCase;

class CustomerRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_sees_only_their_own_bill_lease_and_dashboard_items(): void
    {
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'C1', 'name' => 'Customer House',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 1, 'name' => '1st']);

        $mine = $this->lease($building, $floor, 'Mine', '01710000001', 'A1');
        $other = $this->lease($building, $floor, 'Other', '01710000002', 'A2');

        $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $billing = app(BillingService::class);
        $myBill = $billing->issue($billing->generateForLease($mine, today()->format('Y-m'), $owner));
        $otherBill = $billing->issue($billing->generateForLease($other, today()->format('Y-m'), $owner));

        Complaint::create([
            'ticket_no' => 'CMP-MINE', 'building_id' => $building->id, 'unit_id' => $mine->unit_id, 'tenant_id' => $mine->tenant_id,
            'category' => 'plumbing', 'priority' => 'normal', 'title' => 'My tap', 'status' => 'open',
        ]);
        Complaint::create([
            'ticket_no' => 'CMP-OTHER', 'building_id' => $building->id, 'unit_id' => $other->unit_id, 'tenant_id' => $other->tenant_id,
            'category' => 'electrical', 'priority' => 'urgent', 'title' => 'Other light', 'status' => 'open',
        ]);
        Notice::create(['building_id' => $building->id, 'title' => 'Water off', 'body' => 'Tomorrow', 'starts_on' => today()->toDateString()]);

        $customer = User::factory()->create(['email' => 'next@abc.com']);
        $customer->assignRole('customer_role');
        $customer->buildings()->attach($building->id);
        Tenant::whereKey($mine->tenant_id)->update(['user_id' => $customer->id]);

        $this->actingAs($customer)->get(route('rental.bills.index', ['month' => 'all']))->assertOk()
            ->assertInertia(fn ($page) => $page->has('bills.data', 1)->where('bills.data.0.id', $myBill->id));
        $this->actingAs($customer)->get(route('rental.bills.show', $otherBill))->assertForbidden();
        $this->actingAs($customer)->get(route('rental.leases.show', $other))->assertForbidden();
        $this->actingAs($customer)->get(route('rental.leases.show', $mine))->assertOk()
            ->assertInertia(fn ($page) => $page->where('lease.status', 'active'));

        $dash = $this->actingAs($customer)->get('/dashboard')->assertOk()->viewData('page')['props']['rental'];
        $this->assertSame(1, $dash['complaints']['active']);
        $this->assertSame('My tap', $dash['complaints']['list'][0]['title']);
        $this->assertSame(1, $dash['notices']['live']);
        $this->assertNull($dash['occupancy']);

        $this->actingAs($customer)->get(route('rental.complaints.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('complaints.data', 1));
    }

    private function lease(Building $building, Floor $floor, string $name, string $phone, string $unitNo): Lease
    {
        $unit = Unit::create(['building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => $unitNo, 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => $name, 'phone' => $phone, 'type' => 'family']);

        return Lease::create([
            'lease_no' => 'LS-'.$unitNo, 'building_id' => $building->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 8000, 'due_day' => 5, 'status' => 'active',
        ]);
    }
}
