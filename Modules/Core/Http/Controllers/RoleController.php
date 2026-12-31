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
    public function __construct(private readonly \Modules\Core\Services\AccessService $access) {}

    public function index(Request $request): Response
    {
        $owner = config('cpms.owner_role', 'owner');
        $system = PermissionCatalog::roles();
        $userCounts = DB::table(config('permission.table_names.model_has_roles'))->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');

        return Inertia::render('Admin/Roles/Index', [
            'roles' => Role::with('permissions:id,name')->orderBy('name')->get()->map(function (Role $r) use ($owner, $system, $userCounts) {
                $perms = $r->permissions->pluck('name')->sort()->values();
                // Built-in role with nothing saved yet: show the catalog defaults so the screen is not empty.
                if ($perms->isEmpty() && isset($system[$r->name])) {
                    $perms = collect($system[$r->name])->sort()->values();
                }

                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'is_owner' => $r->name === $owner,
                    'is_system' => array_key_exists($r->name, $system),
                    'users_count' => (int) ($userCounts[$r->id] ?? 0),
                    'permissions' => $perms->all(),
                ];
            }),
            'matrix' => PermissionCatalog::matrix(),
            // what the person looking at this screen may hand out
            'grantable' => $request->user()->hasRole($owner) ? PermissionCatalog::all() : array_values(array_filter(PermissionCatalog::all(), fn ($p) => $request->user()->can($p))),
            'defaults' => collect(PermissionCatalog::roles())->map(fn ($perms) => array_values($perms))->all(),
            'users' => $request->user()->can('core.users.manage')
                ? \App\Models\User::query()->with(['roles:id,name', 'permissionOverrides'])->orderBy('name')->get()->map(function ($u) use ($request) {
                    $overrides = $this->access->overrides($u);

                    return [
                        'id' => $u->id,
                        'name' => $u->name,
                        'email' => $u->email,
                        'roles' => $u->getRoleNames()->values(),
                        'is_owner' => $this->access->isOwner($u),
                        'is_self' => $u->is($request->user()),
                        'category' => $u->categoryName(),
                        'from_roles' => $this->access->rolePermissions($u),
                        'allow' => array_keys(array_filter($overrides, fn ($e) => $e === \Modules\Core\Models\UserPermissionOverride::ALLOW)),
                        'deny' => array_keys(array_filter($overrides, fn ($e) => $e === \Modules\Core\Models\UserPermissionOverride::DENY)),
                    ];
                })
                : [],
            'canUserPermissions' => $request->user()->can('core.users.manage'),
            'assignableRoles' => UserController::assignableRoles($request->user()),
            'viewerIsOwner' => $this->access->isOwner($request->user()),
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
            $sourceRole = Role::findByName($data['copy_from'], 'web');
            $source = $sourceRole->permissions->pluck('name');
            // Built-in role still empty in DB → copy the catalog defaults for that role.
            if ($source->isEmpty()) {
                $source = collect(PermissionCatalog::roles()[$data['copy_from']] ?? []);
            }
            // never copy what the creator cannot give
            $role->syncPermissions($source->filter(fn ($p) => $request->user()->can($p))->values()->all());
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
