<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A sidebar link shown for a permission must open with only that permission. */
class SidebarAccessTest extends TestCase
{
    use RefreshDatabase;

    /** href => permission the sidebar checks (same list as AppSidebar.vue) */
    private const LINKS = [
        '/properties' => 'core.properties.view',
        '/rental/buildings' => 'rental.buildings.view',
        '/rental/units' => 'rental.units.view',
        '/rental/tenants' => 'rental.tenants.view',
        '/rental/leases' => 'rental.leases.view',
        '/rental/leases/renewals' => 'rental.leases.renewals',
        '/rental/bills' => 'rental.bills.view',
        '/rental/payments' => 'rental.payments.view',
        '/rental/due' => 'rental.due.view',
        '/rental/messages' => 'rental.messages.view',
        '/rental/checklist' => 'rental.checklist.view',
        '/rental/checklist/templates' => 'rental.checklist.templates',
        '/rental/notices' => 'rental.notices.view',
        '/rental/complaints' => 'rental.complaints.view',
        '/rental/meters' => 'rental.meters.entry',
        '/rental/maintenance' => 'rental.assets.board',
        '/rental/assets' => 'rental.assets.view',
        '/expenses' => 'core.expenses.view',
        '/petty-cash' => 'core.expenses.view',
        '/recurring-expenses' => 'core.expenses.approve',
        '/rental/income' => 'rental.income.view',
        '/reports' => 'core.reports.view',
        '/rental/analytics' => 'rental.reports.view',
        '/vendors' => 'core.vendors.manage',
        '/payables' => 'core.vendors.manage',
        '/accounting' => 'core.ledger.view',
        '/budget' => 'core.budget.view',
        '/investors' => 'core.investors.manage',
        '/contracts' => 'core.vendors.manage',
        '/documents' => 'core.documents.manage',
        '/vault' => 'core.vault.view',
        '/inventory' => 'core.inventory.manage',
        '/staff' => 'core.staff.manage',
        '/construction' => 'construction.projects.view',
        '/construction/projects' => 'construction.projects.view',
        '/construction/schedule' => 'construction.projects.view',
        '/construction/boq' => 'construction.boq.manage',
        '/construction/budget' => 'construction.budget.view',
        '/construction/materials' => 'construction.materials.view',
        '/construction/workorders' => 'construction.workorders.view',
        '/construction/contractors' => 'construction.workorders.view',
        '/construction/labour' => 'construction.labour.view',
        '/construction/site-reports' => 'construction.sitereport.fill',
        '/construction/quality' => 'construction.quality.manage',
        '/construction/control' => 'construction.planning.manage',
        '/construction/reports' => 'construction.reports.view',
        '/construction/handover' => 'construction.handover.perform',
        '/admin/users' => 'core.users.manage',
        '/admin/master-data' => 'core.settings.manage',
        '/approvals' => 'core.approvals.decide',
        '/audit' => 'core.audit.view',
        '/admin/organization' => 'core.settings.manage',
    ];

    public function test_each_sidebar_link_opens_with_its_own_permission(): void
    {
        $this->seed(CoreDatabaseSeeder::class);
        $failed = [];

        foreach (self::LINKS as $href => $permission) {
            Permission::findOrCreate($permission, 'web');
            $role = Role::create(['name' => 'only_'.md5($href), 'guard_name' => 'web']);
            $role->givePermissionTo($permission);
            $user = User::factory()->create();
            $user->assignRole($role);

            $status = $this->actingAs($user)->get($href)->getStatusCode();
            if ($status === 403 || $status >= 500) {
                $failed[] = "$href ($permission) → $status";
            }
        }

        $this->assertSame([], $failed);
    }
}
