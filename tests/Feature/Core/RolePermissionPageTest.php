<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Support\PermissionCatalog;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Roles screen: selecting / copying a role must surface its default permissions. */
class RolePermissionPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
    }

    public function test_roles_page_lists_catalog_defaults_for_built_in_roles(): void
    {
        $props = $this->actingAs($this->owner)->get(route('admin.roles.index'))
            ->assertOk()
            ->inertiaProps();

        $manager = collect($props['roles'])->firstWhere('name', 'building_manager');
        $this->assertNotEmpty($manager['permissions']);
        $this->assertNotEmpty($props['defaults']['building_manager'] ?? []);
        foreach (array_slice(PermissionCatalog::roles()['building_manager'], 0, 5) as $perm) {
            $this->assertContains($perm, $manager['permissions']);
        }
    }

    public function test_creating_a_role_copies_permissions_from_the_source(): void
    {
        $this->actingAs($this->owner)->post(route('admin.roles.store'), [
            'name' => 'site_supervisor',
            'copy_from' => 'building_manager',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $role = Role::findByName('site_supervisor', 'web');
        $this->assertNotEmpty($role->permissions);
        $this->assertTrue($role->hasPermissionTo('rental.buildings.view'));
    }

    public function test_copy_from_uses_catalog_when_source_role_has_no_saved_permissions(): void
    {
        $guard = Role::findByName('guard', 'web');
        $guard->syncPermissions([]);
        $this->assertCount(0, $guard->fresh()->permissions);

        $this->actingAs($this->owner)->post(route('admin.roles.store'), [
            'name' => 'night_guard',
            'copy_from' => 'guard',
        ])->assertSessionHasNoErrors();

        $created = Role::findByName('night_guard', 'web');
        $this->assertEqualsCanonicalizing(
            PermissionCatalog::roles()['guard'],
            $created->permissions->pluck('name')->all()
        );
    }

    public function test_a_custom_role_is_deleted_only_when_no_user_has_it(): void
    {
        $role = Role::create(['name' => 'temp_role', 'guard_name' => 'web']);
        $user = tap(User::factory()->create(), fn ($u) => $u->assignRole('temp_role'));

        $this->actingAs($this->owner)->delete(route('admin.roles.destroy', $role->id))->assertSessionHas('error');
        $this->assertNotNull(Role::find($role->id));

        $user->removeRole('temp_role');
        $this->actingAs($this->owner)->delete(route('admin.roles.destroy', $role->id))->assertSessionHas('success');
        $this->assertNull(Role::find($role->id));
    }
}
