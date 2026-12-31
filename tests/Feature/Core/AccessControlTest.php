<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_seeds_all_roles_and_permissions(): void
    {
        $names = Role::pluck('name')->all();

        foreach (['owner', 'accountant', 'caretaker', 'project_manager'] as $role) {
            $this->assertContains($role, $names);
        }
        $this->assertNotEmpty(Role::findByName('owner')->permissions);
    }

    public function test_first_registered_user_becomes_owner_second_does_not(): void
    {
        $payload = fn ($email) => ['name' => 'X', 'email' => $email, 'password' => 'password', 'password_confirmation' => 'password'];

        $this->post('/register', $payload('first@example.com'));
        $this->post('/logout');
        $this->post('/register', $payload('second@example.com'));

        $this->assertTrue(User::where('email', 'first@example.com')->first()->hasRole('owner'));
        $this->assertCount(0, User::where('email', 'second@example.com')->first()->roles);
    }

    public function test_owner_can_open_user_admin_but_accountant_cannot(): void
    {
        $this->actingAs($this->userWithRole('owner'))->get('/admin/users')->assertOk();
        $this->actingAs($this->userWithRole('accountant'))->get('/admin/users')->assertForbidden();
    }

    public function test_placeholder_pages_are_gated_by_permission(): void
    {
        $caretaker = $this->userWithRole('caretaker');

        $this->actingAs($caretaker)->get('/rental/tenants')->assertOk();
        $this->actingAs($caretaker)->get('/rental/leases/create')->assertForbidden();
        $this->actingAs($caretaker)->get('/rental/meters')->assertOk();
        $this->actingAs($caretaker)->get('/rental/due')->assertForbidden();
        $this->actingAs($caretaker)->get('/vendors')->assertForbidden();
        $this->actingAs($caretaker)->get('/inventory')->assertForbidden();
    }

    public function test_construction_routes_are_absent_while_module_is_disabled(): void
    {
        // the test environment switches the module on; boot a second application with it off
        $set = function (string $value): void {
            putenv('MODULE_CONSTRUCTION='.$value);
            $_ENV['MODULE_CONSTRUCTION'] = $_SERVER['MODULE_CONSTRUCTION'] = $value;
        };

        $set('false');
        try {
            $this->refreshApplication();
            $this->get('/construction/projects')->assertNotFound();      // with the module on a guest would be sent to the login page
        } finally {
            $set('true');
            $this->refreshApplication();
        }
    }

    public function test_only_users_manager_can_create_users_and_owner_role_is_protected(): void
    {
        $payload = fn () => [
            'name' => 'N', 'email' => 'n'.uniqid().'@example.com', 'password' => 'Str0ng-Pass-123', 'category' => 'management', 'roles' => ['owner'],
        ];

        $this->actingAs($this->userWithRole('general_manager'))->post('/admin/users', $payload())->assertForbidden();

        $this->actingAs($this->userWithRole('owner'))->post('/admin/users', $payload())->assertRedirect();
        $this->assertSame(2, User::role('owner')->count());
    }

    public function test_user_create_follows_staff_management_and_customer_categories(): void
    {
        $this->seed(CoreDatabaseSeeder::class);
        $owner = $this->userWithRole('owner');

        $this->actingAs($owner)->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Users/Index')
            ->has('roleGroups.staff')
            ->has('roleGroups.management')
            ->where('roleGroups.customer', ['customer_role']));

        $this->actingAs($owner)->post('/admin/users', [
            'name' => 'Gate Guard', 'email' => 'guard@example.com', 'password' => 'Str0ng-Pass-123',
            'category' => 'staff', 'roles' => ['guard'],
        ])->assertRedirect();
        $guard = User::where('email', 'guard@example.com')->firstOrFail();
        $this->assertTrue($guard->hasRole('guard'));
        $this->assertSame('staff', $guard->user_type);

        $this->actingAs($owner)->post('/admin/users', [
            'name' => 'Books', 'email' => 'books@example.com', 'password' => 'Str0ng-Pass-123',
            'category' => 'management', 'roles' => ['guard'],
        ])->assertSessionHasErrors('roles');

        $building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'U1', 'name' => 'User House',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 1, 'name' => '1st']);
        $unit = Unit::create(['building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1', 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => 'Rahim', 'phone' => '01710000009', 'type' => 'family']);
        Lease::create([
            'lease_no' => 'LS-U1', 'building_id' => $building->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 8000, 'due_day' => 5, 'status' => 'active',
        ]);

        $this->actingAs($owner)->post('/admin/users', [
            'name' => 'Rahim', 'email' => 'rahim@example.com', 'password' => 'Str0ng-Pass-123',
            'category' => 'customer', 'roles' => ['customer_role'],
        ])->assertSessionHasErrors('tenant_id');

        $this->actingAs($owner)->post('/admin/users', [
            'name' => 'Rahim', 'email' => 'rahim@example.com', 'password' => 'Str0ng-Pass-123',
            'category' => 'customer', 'roles' => ['customer_role'], 'tenant_id' => $tenant->id,
        ])->assertRedirect();

        $customer = User::where('email', 'rahim@example.com')->firstOrFail();
        $this->assertSame(['customer_role'], $customer->getRoleNames()->all());
        $this->assertSame('tenant', $customer->user_type);
        $this->assertSame($customer->id, $tenant->fresh()->user_id);
        $this->assertTrue($customer->buildings()->whereKey($building->id)->exists());

        $this->actingAs($owner)->post('/admin/users', [
            'name' => 'Again', 'email' => 'again@example.com', 'password' => 'Str0ng-Pass-123',
            'category' => 'customer', 'roles' => ['customer_role'], 'tenant_id' => $tenant->id,
        ])->assertSessionHasErrors('tenant_id');

        $this->actingAs($owner)->put("/admin/users/{$customer->id}", [
            'roles' => ['customer_role', 'guard'], 'is_active' => true,
        ])->assertSessionHasErrors('roles');
        $this->assertSame(['customer_role'], $customer->fresh()->getRoleNames()->all());
    }

    public function test_owner_cannot_deactivate_themselves(): void
    {
        $owner = $this->userWithRole('owner');

        $this->actingAs($owner)->put("/admin/users/{$owner->id}", ['roles' => ['owner'], 'is_active' => false])->assertRedirect();

        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_owner_edits_role_permissions_and_reseeding_keeps_them(): void
    {
        $owner = $this->userWithRole('owner');
        $role = Role::findByName('caretaker');
        $this->assertFalse($role->hasPermissionTo('rental.due.view'));

        $permissions = [...$role->permissions->pluck('name')->all(), 'rental.due.view'];
        $this->actingAs($owner)->put("/admin/roles/{$role->id}", ['permissions' => $permissions])->assertRedirect();
        $this->assertTrue($role->fresh()->hasPermissionTo('rental.due.view'));

        $this->seed(RolePermissionSeeder::class);   // a deploy must not undo it
        $this->assertTrue(Role::findByName('caretaker')->hasPermissionTo('rental.due.view'));

        $this->actingAs($this->userWithRole('caretaker'))->get('/rental/due')->assertOk();

        $this->actingAs($owner)->post("/admin/roles/{$role->id}/reset")->assertRedirect();
        $this->assertFalse(Role::findByName('caretaker')->hasPermissionTo('rental.due.view'));
    }

    public function test_owner_role_is_locked_and_roles_screen_needs_permission(): void
    {
        $owner = $this->userWithRole('owner');
        $ownerRole = Role::findByName('owner');

        $this->actingAs($owner)->get('/admin/roles')->assertOk();
        $this->actingAs($owner)->put("/admin/roles/{$ownerRole->id}", ['permissions' => []])->assertForbidden();
        $this->actingAs($this->userWithRole('general_manager'))->get('/admin/roles')->assertForbidden();
    }

    public function test_custom_role_can_be_created_and_deleted(): void
    {
        $owner = $this->userWithRole('owner');

        $this->actingAs($owner)->post('/admin/roles', ['name' => 'site_supervisor', 'copy_from' => 'caretaker'])->assertRedirect();
        $role = Role::findByName('site_supervisor');
        $this->assertTrue($role->hasPermissionTo('rental.units.view'));

        $this->actingAs($owner)->post('/admin/roles', ['name' => 'Bad Name'])->assertSessionHasErrors('name');
        $this->actingAs($owner)->delete('/admin/roles/'.Role::findByName('caretaker')->id)->assertForbidden();
        $this->actingAs($owner)->delete("/admin/roles/{$role->id}")->assertRedirect();
        $this->assertDatabaseMissing('roles', ['name' => 'site_supervisor']);
    }

    public function test_user_wise_permissions_allow_and_deny_on_top_of_the_role(): void
    {
        $owner = $this->userWithRole('owner');
        $user = $this->userWithRole('caretaker');
        $this->assertTrue($user->can('rental.payments.receive'));
        $this->assertFalse($user->can('rental.due.view'));

        $this->actingAs($owner)->put("/admin/users/{$user->id}/permissions", [
            'allow' => ['rental.due.view'],
            'deny' => ['rental.payments.receive'],
        ])->assertRedirect();

        $user = User::find($user->id);
        $this->assertTrue($user->can('rental.due.view'));
        $this->assertFalse($user->can('rental.payments.receive'));
        $this->assertTrue($user->can('rental.payments.view'));   // untouched

        $this->actingAs($user)->get('/rental/due')->assertOk();

        // the buttons the page shows follow the same rule
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.permissions', fn ($p) => collect($p)->contains('rental.due.view') && ! collect($p)->contains('rental.payments.receive')));

        $this->actingAs($owner)->get("/admin/users/{$user->id}/permissions")->assertOk();
        $this->actingAs($owner)->put("/admin/users/{$user->id}/permissions", ['allow' => [], 'deny' => []])->assertRedirect();
        $this->assertTrue(User::find($user->id)->can('rental.payments.receive'));
    }

    public function test_nobody_changes_their_own_or_an_owners_user_permissions(): void
    {
        $owner = $this->userWithRole('owner');
        $other = $this->userWithRole('owner');
        $gm = $this->userWithRole('general_manager');
        $gm->givePermissionTo('core.users.manage');

        $this->actingAs($gm)->put("/admin/users/{$gm->id}/permissions", ['allow' => ['core.roles.manage'], 'deny' => []])->assertForbidden();
        $this->actingAs($gm)->put("/admin/users/{$other->id}/permissions", ['allow' => [], 'deny' => []])->assertForbidden();
        $this->actingAs($owner)->put("/admin/users/{$other->id}/permissions", ['allow' => [], 'deny' => []])->assertStatus(422);
    }

    public function test_deactivated_user_is_logged_out(): void
    {
        $user = $this->userWithRole('caretaker');
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }
}
