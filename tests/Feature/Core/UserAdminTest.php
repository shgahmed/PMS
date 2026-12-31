<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Property;
use Modules\Rental\Models\Tenant;
use Tests\TestCase;

class UserAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = $this->userWithRole('owner');
    }

    private function userWithRole(string $role): User
    {
        return tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
    }

    public function test_user_is_created_without_role_and_category_and_property_access_can_change(): void
    {
        $org = Organization::current()->id;
        $building = Building::create(['org_id' => $org, 'code' => 'UA1', 'name' => 'UA House', 'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational']);
        $land = Property::create(['org_id' => $org, 'code' => 'UA-L', 'name' => 'UA Land', 'kind' => 'land', 'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true]);

        $this->actingAs($this->owner)->post('/admin/users', [
            'name' => 'New Manager', 'email' => 'nm@example.com', 'password' => 'Str0ng-Pass-123',
            'category' => 'management', 'property_ids' => [$land->id],
        ])->assertSessionHasNoErrors();

        $user = User::where('email', 'nm@example.com')->firstOrFail();
        $this->assertSame('management', $user->categoryName());
        $this->assertCount(0, $user->roles);
        $this->assertTrue(Property::visibleTo($user)->whereKey($land->id)->exists());

        $this->actingAs($this->owner)->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page
            ->where('canDelete', true)
            ->where('properties', fn ($p) => collect($p)->pluck('id')->contains($land->id) && collect($p)->pluck('id')->contains($building->property_id)));

        $this->actingAs($this->owner)->put("/admin/users/{$user->id}/buildings", ['property_ids' => [$land->id, $building->property_id]])->assertSessionHasNoErrors();
        $this->assertTrue(Building::visibleTo($user)->whereKey($building->id)->exists());
        $this->actingAs($this->owner)->put("/admin/users/{$user->id}/buildings", ['property_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $user->buildings()->count() + $user->properties()->count());

        // Roles come later and do not move the chosen category.
        $this->actingAs($this->owner)->get('/admin/roles')->assertOk()->assertInertia(fn ($page) => $page->has('assignableRoles'));
        $this->actingAs($this->owner)->put("/admin/users/{$user->id}", ['roles' => ['guard']])->assertSessionHasNoErrors();
        $this->assertSame('management', $user->fresh()->categoryName());
        $this->actingAs($this->owner)->put("/admin/users/{$user->id}/category", ['category' => 'staff'])->assertSessionHasNoErrors();
        $this->assertSame('staff', $user->fresh()->categoryName());
        $this->assertTrue($user->fresh()->hasRole('guard'));

        $this->actingAs($this->owner)->put("/admin/users/{$user->id}", ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertTrue($user->fresh()->hasRole('guard'));

        $tenant = Tenant::create(['name' => 'Rahim', 'phone' => '01710000019', 'type' => 'family']);
        $this->actingAs($this->owner)->put("/admin/users/{$user->id}/category", ['category' => 'customer'])->assertSessionHasErrors('tenant_id');
        $this->actingAs($this->owner)->put("/admin/users/{$user->id}/category", ['category' => 'customer', 'tenant_id' => $tenant->id])->assertSessionHasNoErrors();
        $this->assertSame(['customer_role'], $user->fresh()->getRoleNames()->all());
        $this->assertSame($user->id, $tenant->fresh()->user_id);

        $this->actingAs($this->owner)->put("/admin/users/{$user->id}/category", ['category' => 'staff'])->assertSessionHasNoErrors();
        $this->assertSame('staff', $user->fresh()->categoryName());
        $this->assertNull($tenant->fresh()->user_id);

        $this->actingAs($this->owner)->put("/admin/users/{$this->owner->id}/category", ['category' => 'customer', 'tenant_id' => $tenant->id])->assertSessionHasErrors('category');
    }

    public function test_only_an_owner_can_delete_a_user(): void
    {
        $admin = $this->userWithRole('general_manager');
        $admin->givePermissionTo('core.users.manage');
        $target = $this->userWithRole('caretaker');

        $this->actingAs($admin)->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page->where('canDelete', false));
        $this->actingAs($admin)->delete("/admin/users/{$target->id}")->assertForbidden();
        $this->actingAs($admin)->put("/admin/users/{$target->id}", ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($target->fresh()->is_active);

        $this->actingAs($this->owner)->delete("/admin/users/{$this->owner->id}")->assertSessionHas('error');
        $this->assertNotNull($this->owner->fresh());

        $this->actingAs($this->owner)->delete("/admin/users/{$target->id}")->assertSessionHas('success');
        $this->assertNull($target->fresh());
    }

    public function test_only_an_owner_can_change_an_existing_user_password(): void
    {
        $admin = $this->userWithRole('general_manager');
        $admin->givePermissionTo('core.users.manage');
        $target = User::factory()->create(['email' => 'staff-login@example.com']);
        $target->assignRole('caretaker');

        $this->actingAs($admin)->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page->where('canChangePassword', false));
        $this->actingAs($admin)->put("/admin/users/{$target->id}/password", [
            'password' => 'New-Pass-123',
            'password_confirmation' => 'New-Pass-123',
        ])->assertForbidden();

        $this->actingAs($this->owner)->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page->where('canChangePassword', true));
        $this->actingAs($this->owner)->put("/admin/users/{$target->id}/password", [
            'password' => 'New-Pass-123',
            'password_confirmation' => 'different',
        ])->assertSessionHasErrors('password');

        $this->actingAs($this->owner)->put("/admin/users/{$target->id}/password", [
            'password' => 'New-Pass-123',
            'password_confirmation' => 'New-Pass-123',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->post('/logout');
        $this->post('/login', ['email' => 'staff-login@example.com', 'password' => 'New-Pass-123'])->assertRedirect();
        $this->assertAuthenticatedAs($target->fresh());
    }
}
