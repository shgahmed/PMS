<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Support\PermissionCatalog;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Role-wise permissions: what each role may see and do. */
class RoleController
{
    public function index(Request $request): Response
    {
        $owner = config('cpms.owner_role', 'owner');
        $system = PermissionCatalog::roles();
        $userCounts = DB::table(config('permission.table_names.model_has_roles'))->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');

        return Inertia::render('Admin/Roles/Index', [
            'roles' => Role::with('permissions:id,name')->orderBy('name')->get()->map(fn (Role $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'is_owner' => $r->name === $owner,
                'is_system' => array_key_exists($r->name, $system),
                'users_count' => (int) ($userCounts[$r->id] ?? 0),
                'permissions' => $r->permissions->pluck('name')->sort()->values(),
            ]),
            'matrix' => PermissionCatalog::matrix(),
            // what the person looking at this screen may hand out
            'grantable' => $request->user()->hasRole($owner) ? PermissionCatalog::all() : array_values(array_filter(PermissionCatalog::all(), fn ($p) => $request->user()->can($p))),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('roles', 'name')->where('guard_name', 'web')],
            'copy_from' => ['nullable', 'string', Rule::exists('roles', 'name')],
        ], [
            'name.regex' => 'Use small letters, numbers and underscore only, e.g. site_supervisor.',
        ]);

        $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);

        if (! empty($data['copy_from'])) {
            // never copy what the creator cannot give
            $source = Role::findByName($data['copy_from'], 'web')->permissions->pluck('name')
                ->filter(fn ($p) => $request->user()->can($p))->all();
            $role->syncPermissions($source);
        }

        return back()->with('success', 'Role created.');
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $this->guardOwnerRole($role);

        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(PermissionCatalog::all())],
        ]);

        $current = $role->permissions->pluck('name')->all();
        $hidden = array_values(array_diff($current, $this->visible()));   // permissions of switched-off modules stay as they are
        $submitted = array_values(array_unique($data['permissions']));

        // You can hand out only what you have yourself, and you cannot take away what you do not have.
        $changed = array_merge(array_diff($submitted, $current), array_diff(array_intersect($current, $this->visible()), $submitted));
        foreach ($changed as $permission) {
            abort_unless($request->user()->can($permission), 403, "You do not have the permission '$permission' yourself.");
        }

        $role->syncPermissions(array_merge($submitted, $hidden));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return back()->with('success', 'Role permissions saved.');
    }

    /** Put a built-in role back to what the catalog says. */
    public function reset(Request $request, Role $role): RedirectResponse
    {
        $this->guardOwnerRole($role);
        $defaults = PermissionCatalog::roles()[$role->name] ?? null;
        abort_if($defaults === null, 404);

        foreach (array_merge($defaults, $role->permissions->pluck('name')->all()) as $permission) {
            abort_unless($request->user()->can($permission), 403, "You do not have the permission '$permission' yourself.");
        }

        $role->syncPermissions($defaults);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return back()->with('success', 'Role reset to default.');
    }

    public function destroy(Role $role): RedirectResponse
    {
        $this->guardOwnerRole($role);
        abort_if(array_key_exists($role->name, PermissionCatalog::roles()), 403, 'Built-in roles cannot be deleted.');

        if (DB::table(config('permission.table_names.model_has_roles'))->where('role_id', $role->id)->exists()) {
            return back()->with('error', 'Remove this role from its users first.');
        }

        $role->delete();

        return back()->with('success', 'Role deleted.');
    }

    private function guardOwnerRole(Role $role): void
    {
        abort_if($role->name === config('cpms.owner_role', 'owner'), 403, 'The owner role always has every permission.');
    }

    /** @return list<string> permissions of modules that are switched on */
    private function visible(): array
    {
        return collect(PermissionCatalog::matrix())->flatMap(fn ($m) => collect($m['resources'])->flatMap(fn ($r) => array_column($r['permissions'], 'name')))->all();
    }
}
