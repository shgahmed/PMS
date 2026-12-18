<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Building;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\VendorContract;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Lease;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_builds_a_complete_picture_and_is_safe_to_run_twice(): void
    {
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(2, Building::whereIn('code', ['DEMO-A', 'DEMO-B'])->count());
        $this->assertGreaterThan(10, Lease::count());
        $this->assertGreaterThan(20, Bill::count());
        $this->assertSame(4, Asset::count());
        $this->assertSame(4, VendorContract::count());
        $this->assertSame(3, Complaint::count());
        // Demo inbox: big expense + big PO + construction waiting requisition.
        $this->assertSame(3, Approval::where('status', 'pending')->count());
        $this->assertSame(2, PurchaseOrder::count());

        $leases = Lease::count();
        $this->seed(DemoDataSeeder::class);
        $this->assertSame($leases, Lease::count());

        // every role's dashboard still opens with this data
        foreach (['demo.manager@cpms.test', 'demo.accountant@cpms.test', 'demo.caretaker@cpms.test'] as $email) {
            $this->actingAs(User::where('email', $email)->firstOrFail())->get('/dashboard')->assertOk();
        }
    }
}
