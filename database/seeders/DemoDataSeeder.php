<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Item;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAttendance;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorContract;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\NumberSeries;
use Modules\Core\Services\PayrollService;
use Modules\Core\Services\PurchaseOrderService;
use Modules\Core\Services\StockService;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\AssetService;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\ComplaintService;
use Modules\Rental\Services\LeaseService;
use Modules\Rental\Services\PaymentService;

/**
 * Sample data so every screen has something to show. Development only.
 *
 *   php artisan db:seed --class=DemoDataSeeder
 *
 * Safe to run twice (it stops if the demo buildings already exist). Everything it creates is under the two
 * buildings coded DEMO-A and DEMO-B plus four demo logins (password: "password").
 */
class DemoDataSeeder extends Seeder
{
    private User $owner;

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('Demo data is for development only.');

            return;
        }

        $this->call(CoreDatabaseSeeder::class);
        if (config('cpms.modules.rental')) {
            $this->call(\Modules\Rental\Database\Seeders\RentalDatabaseSeeder::class);
        }

        if (Building::where('code', 'DEMO-A')->exists()) {
            $this->command?->warn('Rental demo data is already there — skipping rental buildings.');
        } else {
            $this->owner = User::role(config('cpms.owner_role', 'owner'))->first()
                ?? tap(User::factory()->create(['name' => 'Demo Owner', 'email' => 'demo.owner@cpms.test']), fn ($u) => $u->assignRole('owner'));

            [$a, $b] = $this->buildings();
            $this->users($a, $b);
            $vendors = $this->vendors();
            $this->rentRoll([$a, $b]);
            $this->billing([$a, $b]);
            $this->money([$a, $b], $vendors);
            $this->staff([$a, $b]);
            $this->inventory([$a, $b], $vendors);
            $this->assets($a, $b, $vendors);
            $this->contracts($a, $vendors);
            $this->complaints($a);

            $this->command?->info('Rental demo created. Logins: demo.manager@cpms.test, demo.accountant@cpms.test, demo.caretaker@cpms.test (password: password).');
        }

        if (config('cpms.modules.construction')) {
            $this->call(\Modules\Construction\Database\Seeders\ConstructionDemoSeeder::class);
        }
    }

    /** @return array{0: Building, 1: Building} */
    private function buildings(): array
    {
        $org = Organization::current();
        $make = function (string $code, string $name, string $address, int $floors, int $perFloor) use ($org) {
            $b = Building::create([
                'org_id' => $org->id, 'code' => $code, 'name' => $name, 'address' => $address,
                'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
            ]);
            Store::create(['name' => "$name Store", 'building_id' => $b->id]);

            foreach (range(1, $floors) as $level) {
                $floor = Floor::create(['building_id' => $b->id, 'level_no' => $level, 'name' => $level.'th']);
                foreach (range(1, $perFloor) as $n) {
                    Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => $level.chr(64 + $n), 'status' => 'vacant']);
                }
            }

            return $b;
        };

        return [
            $make('DEMO-A', 'Elegant Tower', 'House 12, Road 5, Dhanmondi, Dhaka', 4, 3),
            $make('DEMO-B', 'Green Villa', 'Plot 8, Sector 7, Uttara, Dhaka', 3, 2),
        ];
    }

    private function users(Building $a, Building $b): void
    {
        $make = function (string $role, string $name, string $email, array $buildings) {
            $u = User::factory()->create(['name' => $name, 'email' => $email, 'password' => 'password']);
            $u->assignRole($role);
            $u->buildings()->attach(collect($buildings)->pluck('id'));
        };

        $make('building_manager', 'Karim Hossain (Manager)', 'demo.manager@cpms.test', [$a]);
        $make('accountant', 'Nasrin Akter (Accountant)', 'demo.accountant@cpms.test', [$a, $b]);
        $make('caretaker', 'Abul Kalam (Caretaker)', 'demo.caretaker@cpms.test', [$a]);
    }

    /** @return array<string, Vendor> */
    private function vendors(): array
    {
        $v = fn (string $key, string $name, string $type, string $phone) => Vendor::create(['name' => $name, 'type' => $type, 'phone' => $phone, 'is_active' => true]);

        return [
            'lift' => $v('lift', 'Otis Service Bangladesh', 'amc', '01711000001'),
            'gen' => $v('gen', 'Power Solutions Ltd', 'amc', '01711000002'),
            'hardware' => $v('hardware', 'Karim Hardware & Electric', 'supplier', '01711000003'),
            'security' => $v('security', 'Safe Guard Security', 'service', '01711000004'),
            'insurance' => $v('insurance', 'Delta Insurance', 'service', '01711000005'),
        ];
    }

    /** @param  list<Building>  $buildings */
    private function rentRoll(array $buildings): void
    {
        $names = ['Rahim Uddin', 'Shirin Sultana', 'Jamal Hossain', 'Farhana Yasmin', 'Mizanur Rahman', 'Salma Begum', 'Tanvir Ahmed', 'Nusrat Jahan', 'Habib Ullah', 'Rokeya Khatun', 'Arif Chowdhury', 'Mitu Akter', 'Sohel Rana', 'Lipi Rani'];
        $leases = app(LeaseService::class);
        $i = 0;

        foreach ($buildings as $b) {
            $units = Unit::where('building_id', $b->id)->orderBy('floor_id')->orderBy('unit_no')->get();
            foreach ($units as $k => $unit) {
                if ($k % 5 === 4) {
                    continue;   // keep some units vacant
                }
                $tenant = Tenant::create(['name' => $names[$i % count($names)], 'phone' => '01720'.str_pad((string) (1000 + $i), 6, '0', STR_PAD_LEFT), 'type' => 'family']);
                $leases->create([
                    'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
                    'start_date' => today()->subMonths(8)->startOfMonth()->toDateString(),
                    // one lease about to expire, one already running out in two months, the rest comfortably long
                    'end_date' => match (true) {
                        $i === 1 => today()->addDays(20)->toDateString(),
                        $i === 4 => today()->addMonths(2)->toDateString(),
                        default => today()->addMonths(10)->toDateString(),
                    },
                    'rent' => 12000 + ($k % 4) * 2500, 'due_day' => 5, 'status' => 'active',
                ], $this->owner);
                $i++;
            }
        }
    }

    /** @param  list<Building>  $buildings */
    private function billing(array $buildings): void
    {
        $billing = app(BillingService::class);
        $pay = app(PaymentService::class);

        foreach ([2, 1, 0] as $back) {
            $month = today()->subMonths($back)->format('Y-m');
            foreach ($buildings as $b) {
                $billing->generateForBuilding($b, $month, $this->owner);
                $billing->issueDrafts($b, $month);
            }
        }

        // Last two months: most tenants paid in full, a few paid half or nothing. This month: just a few.
        $bills = \Modules\Rental\Models\Bill::query()->where('status', '!=', 'cancelled')->orderBy('period_month')->orderBy('id')->get();
        foreach ($bills as $n => $bill) {
            $isCurrent = $bill->period_month === today()->format('Y-m');
            $share = match (true) {
                $n % 7 === 3 => 0.0,                       // never paid -> shows in "defaulters"
                $n % 5 === 2 => 0.5,
                $isCurrent => ($n % 3 === 0 ? 1.0 : 0.0),
                default => 1.0,
            };
            if ($share <= 0) {
                continue;
            }
            $pay->receive($bill->tenant, $bill->building_id, [
                'amount' => round((float) $bill->total * $share, 2), 'date' => min(today()->toDateString(), Carbon::parse($bill->due_date)->addDays(2)->toDateString()),
                'method' => $n % 2 ? 'bkash' : 'cash', 'bill_id' => $bill->id,
            ], $this->owner);
        }
    }

    /**
     * @param  list<Building>  $buildings
     * @param  array<string, Vendor>  $vendors
     */
    private function money(array $buildings, array $vendors): void
    {
        $expenses = app(ExpenseService::class);
        $cat = fn (string $name) => (ExpenseCategory::where('name', $name)->first() ?? ExpenseCategory::first())->id;

        foreach ([2, 1, 0] as $back) {
            $base = today()->subMonths($back)->startOfMonth();
            foreach ($buildings as $b) {
                $rows = [
                    ['Lift', 4500, $vendors['lift']->id],
                    ['Generator / IPS', 3200, $vendors['gen']->id],
                    ['Maintenance - Electrical', 1800, $vendors['hardware']->id],
                    ['Security & Safety', 9000, $vendors['security']->id],
                ];
                foreach ($rows as $j => [$category, $amount, $vendorId]) {
                    $date = $base->copy()->addDays(3 + $j * 5);
                    if ($date->isFuture()) {
                        continue;
                    }
                    $expenses->create([
                        'building_id' => $b->id, 'category_id' => $cat($category), 'vendor_id' => $vendorId,
                        'date' => $date->toDateString(), 'amount' => $amount, 'payment_method' => 'cash',
                    ], $this->owner);
                }
            }
        }

        // one big expense that waits for approval
        $expenses->create([
            'building_id' => $buildings[0]->id, 'category_id' => $cat('Maintenance - Civil'),
            'date' => today()->toDateString(), 'amount' => 85000, 'payment_method' => 'bank',
        ], User::role('building_manager')->first());

        foreach ($buildings as $b) {
            OtherIncome::create(['building_id' => $b->id, 'source' => 'parking', 'amount' => 6000, 'date' => today()->subDays(3)->toDateString()]);
        }
    }

    /** @param  list<Building>  $buildings */
    private function staff(array $buildings): void
    {
        $series = app(NumberSeries::class);
        $people = [
            [0, 'Abul Kalam', 'caretaker', 14000], [0, 'Rafiq Mia', 'guard', 11000], [0, 'Salma Khatun', 'cleaner', 9000],
            [1, 'Jahangir Alam', 'guard', 11000], [1, 'Morium Begum', 'cleaner', 9000],
        ];

        $made = [];
        foreach ($people as [$bi, $name, $designation, $salary]) {
            $made[] = Staff::create([
                'code' => $series->next('staff'), 'name' => $name, 'designation' => $designation, 'building_id' => $buildings[$bi]->id,
                'joined_on' => today()->subYear()->toDateString(), 'is_active' => true, 'salary_type' => 'monthly', 'base_salary' => $salary, 'pay_method' => 'cash',
            ]);
        }

        foreach ($made as $s => $staff) {
            foreach (range(1, 10) as $d) {
                $date = today()->subDays($d);
                StaffAttendance::create([
                    'staff_id' => $staff->id, 'date' => $date->toDateString(), 'recorded_by' => $this->owner->id,
                    'status' => $date->isFriday() ? 'holiday' : (($d + $s) % 9 === 0 ? 'absent' : (($d + $s) % 7 === 0 ? 'late' : 'present')),
                ]);
            }
        }

        $payroll = app(PayrollService::class);
        $last = today()->subMonth()->format('Y-m');
        foreach ($buildings as $b) {
            $sheet = $payroll->generate($last, $b->id, $this->owner);
            $payroll->finalize($sheet, $this->owner);
        }
    }

    /**
     * @param  list<Building>  $buildings
     * @param  array<string, Vendor>  $vendors
     */
    private function inventory(array $buildings, array $vendors): void
    {
        $stock = app(StockService::class);
        $items = [
            ['LED bulb 12W', 'pcs', 40, 120], ['Floor cleaner', 'ltr', 10, 180], ['Phenyl', 'ltr', 10, 90],
            ['Mop', 'pcs', 4, 250], ['PVC pipe 1"', 'pcs', 6, 420], ['Garbage bag (roll)', 'pcs', 10, 110],
        ];
        $made = [];
        foreach ($items as [$name, $unit, $min, $cost]) {
            $made[] = [Item::create(['name' => $name, 'unit' => $unit, 'min_stock' => $min, 'unit_cost' => $cost]), $cost];
        }

        foreach ($buildings as $bi => $b) {
            $store = Store::where('building_id', $b->id)->firstOrFail();
            $stock->receive([
                'store_id' => $store->id, 'date' => today()->subDays(20)->toDateString(), 'vendor_id' => $vendors['hardware']->id, 'reference' => 'CH-'.(100 + $bi),
                'lines' => array_map(fn ($m) => ['item_id' => $m[0]->id, 'qty' => $m[0]->min_stock * 2, 'unit_cost' => $m[1]], $made),
            ], $this->owner);
            // use up enough LED bulbs to fall below the minimum -> low-stock card
            $stock->issue([
                'store_id' => $store->id, 'date' => today()->subDays(5)->toDateString(), 'building_id' => $b->id, 'purpose' => 'Corridor lights',
                'lines' => [['item_id' => $made[0][0]->id, 'qty' => 50]],
            ], $this->owner);
        }

        // purchase orders: a small one (auto-approved, half received) and a big one waiting for approval
        $orders = app(PurchaseOrderService::class);
        $store = Store::where('building_id', $buildings[0]->id)->firstOrFail();
        $manager = User::role('building_manager')->first();

        $small = $orders->submit($orders->save([
            'vendor_id' => $vendors['hardware']->id, 'store_id' => $store->id, 'order_date' => today()->subDays(4)->toDateString(),
            'lines' => [['item_id' => $made[4][0]->id, 'qty' => 20, 'unit_cost' => 420], ['item_id' => $made[0][0]->id, 'qty' => 60, 'unit_cost' => 120]],
        ], $manager), $manager);
        $orders->receive($small, ['date' => today()->subDay()->toDateString(), 'reference' => 'CH-200', 'lines' => [['line_id' => $small->lines()->first()->id, 'qty' => 12]]], $this->owner);

        $orders->submit($orders->save([
            'vendor_id' => $vendors['hardware']->id, 'store_id' => $store->id, 'order_date' => today()->toDateString(),
            'lines' => [['item_id' => $made[4][0]->id, 'qty' => 200, 'unit_cost' => 420]],
        ], $manager), $manager);
    }

    /** @param  array<string, Vendor>  $vendors */
    private function assets(Building $a, Building $b, array $vendors): void
    {
        $svc = app(AssetService::class);
        $manager = User::role('building_manager')->first();
        $mk = fn (Building $bld, string $name, string $cat, ?Vendor $v, int $warrantyDays) => Asset::create([
            'building_id' => $bld->id, 'name' => $name, 'category' => $cat, 'status' => 'active', 'vendor_id' => $v?->id,
            'installed_on' => today()->subYears(2)->toDateString(), 'warranty_until' => today()->addDays($warrantyDays)->toDateString(), 'location' => 'Ground floor',
        ]);

        $lift = $mk($a, 'Passenger lift', 'lift', $vendors['lift'], 400);
        $gen = $mk($a, 'Generator 60 kVA', 'generator', $vendors['gen'], 40);
        $pump = $mk($a, 'Water pump', 'pump', null, -100);
        $liftB = $mk($b, 'Passenger lift', 'lift', $vendors['lift'], 200);

        $sch = fn (Asset $asset, string $title, int $every, string $unit, int $dueIn) => $svc->saveSchedule($asset, [
            'title' => $title, 'every' => $every, 'unit' => $unit, 'next_due_on' => today()->addDays($dueIn)->toDateString(), 'assignee_id' => $manager->id,
        ]);

        $liftService = $sch($lift, 'Monthly lift service', 1, 'month', -3);   // overdue
        $sch($gen, 'Oil and filter change', 3, 'month', 5);                    // due this week
        $sch($pump, 'Check bearings', 6, 'month', 90);
        $sch($liftB, 'Monthly lift service', 1, 'month', 12);

        $svc->perform($lift, $liftService, ['done_on' => today()->subMonth()->toDateString(), 'note' => 'Greased guide rails', 'cost' => 4500, 'payment_method' => 'cash'], $this->owner);
        // performing moved the date forward; push it back so the demo still shows an overdue job
        $liftService->refresh()->update(['next_due_on' => today()->subDays(3)->toDateString()]);
    }

    /** @param  array<string, Vendor>  $vendors */
    private function contracts(Building $a, array $vendors): void
    {
        $c = fn (string $vendor, ?int $building, string $type, string $title, int $startAgo, ?int $endIn, float $amount) => VendorContract::create([
            'vendor_id' => $vendors[$vendor]->id, 'building_id' => $building, 'type' => $type, 'title' => $title, 'status' => 'active',
            'start_on' => today()->subDays($startAgo)->toDateString(), 'end_on' => $endIn === null ? null : today()->addDays($endIn)->toDateString(),
            'amount' => $amount, 'billing_cycle' => 'yearly', 'remind_days' => 30,
        ]);

        $c('lift', $a->id, 'amc', 'Lift AMC', 345, 20, 54000);              // expiring soon
        $c('gen', $a->id, 'amc', 'Generator AMC', 375, -10, 36000);         // expired
        $c('insurance', null, 'insurance', 'Fire insurance (all buildings)', 100, 265, 95000);
        $c('security', $a->id, 'service', 'Security guard service', 60, null, 108000);
    }

    private function complaints(Building $a): void
    {
        $svc = app(ComplaintService::class);
        $unit = Unit::where('building_id', $a->id)->orderBy('id')->first();
        $caretaker = User::role('caretaker')->first();

        $svc->create(['building_id' => $a->id, 'unit_id' => $unit->id, 'category' => 'plumbing', 'priority' => 'normal', 'title' => 'Kitchen tap is leaking'], $caretaker);
        $svc->create(['building_id' => $a->id, 'unit_id' => null, 'category' => 'lift', 'priority' => 'urgent', 'title' => 'Lift stops between floors'], $caretaker);
        $svc->create(['building_id' => $a->id, 'unit_id' => $unit->id, 'category' => 'electrical', 'priority' => 'high', 'title' => 'No power in bedroom'], $this->owner);
    }
}
