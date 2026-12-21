<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\UserPermissionOverride;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PropertyButtonPermissionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
    }

    private function viewer(): User
    {
        $role = Role::findOrCreate('button_viewer', 'web');
        $role->syncPermissions(['core.properties.view']);

        return tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
    }

    public function test_roles_page_includes_users_for_user_wise_permissions(): void
    {
        $user = $this->viewer();

        $props = $this->actingAs($this->owner)->get(route('admin.roles.index'))
            ->assertOk()
            ->inertiaProps();

        $this->assertTrue($props['canUserPermissions']);
        $row = collect($props['users'])->firstWhere('id', $user->id);
        $this->assertNotNull($row);
        $this->assertContains('core.properties.view', $row['from_roles']);

        $names = collect($props['matrix'])->flatMap(fn ($m) => collect($m['resources'])->flatMap(fn ($r) => array_column($r['permissions'], 'name')));
        foreach ([
            'core.properties.add_building', 'core.properties.add_land', 'core.properties.add_vehicle', 'core.properties.add_other',
            'construction.projects.view', 'rental.buildings.view', 'rental.units.view', 'rental.tenants.view',
        ] as $permission) {
            $this->assertContains($permission, $names->all());
        }
    }

    public function test_user_wise_allow_shows_only_granted_property_buttons(): void
    {
        $user = $this->viewer();
        $user->permissionOverrides()->create(['permission' => 'core.properties.add_land', 'effect' => UserPermissionOverride::ALLOW]);
        $user->permissionOverrides()->create(['permission' => 'rental.tenants.view', 'effect' => UserPermissionOverride::ALLOW]);

        $props = $this->actingAs($user->fresh())->get(route('core.properties.index'))
            ->assertOk()
            ->inertiaProps();

        $this->assertFalse($props['canAdd']['building']);
        $this->assertTrue($props['canAdd']['land']);
        $this->assertFalse($props['canAdd']['vehicle']);
        $this->assertFalse($props['canAdd']['other']);
        $this->assertTrue($user->fresh()->can('rental.tenants.view'));

        $this->actingAs($user->fresh())->get(route('core.properties.create', ['kind' => 'land']))->assertOk();
        $this->actingAs($user->fresh())->get(route('core.properties.create', ['kind' => 'vehicle']))->assertForbidden();
        $this->actingAs($user->fresh())->get(route('rental.buildings.create'))->assertForbidden();
    }

    public function test_user_wise_deny_hides_add_button_even_when_role_allows_it(): void
    {
        $user = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $user->permissionOverrides()->create(['permission' => 'core.properties.add_building', 'effect' => UserPermissionOverride::DENY]);

        $props = $this->actingAs($user->fresh())->get(route('core.properties.index'))
            ->assertOk()
            ->inertiaProps();

        $this->assertFalse($props['canAdd']['building']);
        $this->assertTrue($props['canAdd']['land']);
        $this->actingAs($user->fresh())->get(route('rental.buildings.create'))->assertForbidden();
    }

    public function test_admin_can_save_user_wise_project_building_unit_tenant_permissions(): void
    {
        $user = $this->viewer();

        $this->actingAs($this->owner)->put(route('admin.users.permissions.update', $user), [
            'allow' => ['construction.projects.view', 'rental.buildings.view', 'rental.units.view', 'rental.tenants.manage', 'core.properties.add_other'],
            'deny' => [],
        ])->assertRedirect();

        $fresh = $user->fresh();
        foreach (['construction.projects.view', 'rental.buildings.view', 'rental.units.view', 'rental.tenants.manage', 'core.properties.add_other'] as $permission) {
            $this->assertTrue($fresh->can($permission), $permission);
        }
    }
}
