<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Smoke: every Rental report registered in RentalServiceProvider opens via the Core report center. */
class ReportCenterSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_rental_report_show_returns_ok(): void
    {
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);

        $keys = ['collection', 'aging', 'occupancy', 'deposits', 'lease_expiry', 'tenants', 'complaints', 'tax'];

        foreach ($keys as $key) {
            $this->actingAs($owner)->get(route('core.reports.show', $key))->assertOk();
        }
    }
}
