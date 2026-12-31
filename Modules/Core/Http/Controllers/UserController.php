<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\QueryException;
use Modules\Core\Models\Building;
use Modules\Core\Models\Property;
use Modules\Core\Models\UserPermissionOverride;
use Modules\Core\Services\AccessService;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Support\PermissionCatalog;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Spatie\Permission\Models\Role;

class UserController
{
    public function __construct(private AccessService $access) {}

    public function index(Request $request): Response
    {
        $tenantNames = $this->tenantNamesByUser();
        $roleNames = Role::orderBy('name')->pluck('name')->all();

        return Inertia::render('Admin/Users/Index', [
            'users' => User::query()
                ->with(['roles:id,name', 'buildings:core_buildings.id,core_buildings.property_id', 'properties:core_properties.id'])
                ->withCount('permissionOverrides')
                ->orderBy('name')
                ->get()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'phone' => $u->phone,
                    'avatar' => $u->avatar,
                    'is_active' => (bool) $u->is_active,
                    'is_owner' => $u->hasRole(config('cpms.owner_role')),
                    'roles' => $u->roles->pluck('name')->values(),
                    'category' => $u->categoryName(),
                    'tenant' => $tenantNames[$u->id] ?? null,
                    'sees_all_buildings' => $u->hasAnyRole([config('cpms.owner_role'), 'general_manager']),
                    'building_ids' => $u->buildings->pluck('id')->values(),
                    'property_ids' => $u->properties->pluck('id')->merge($u->buildings->pluck('property_id'))->filter()->map(fn ($id) => (int) $id)->unique()->values(),
                    'overrides_count' => $u->permission_overrides_count,
                    'last_login_at' => $u->last_login_at?->diffForHumans(),
                ]),
            'roles' => $roleNames,
            'roleGroups' => [
                'staff' => PermissionCatalog::rolesForCategory('staff', $roleNames),
                'management' => PermissionCatalog::rolesForCategory('management', $roleNames),
                'customer' => PermissionCatalog::rolesForCategory('customer', $roleNames),
            ],
            'tenants' => $this->unlinkedTenants(),
            'properties' => Property::orderBy('name')->get(['id', 'code', 'name', 'kind']),
            'canDelete' => $this->access->isOwner($request->user()),
            'canChangePassword' => $this->access->isOwner($request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30', 'unique:users,phone'],
            'password' => ['required', Password::defaults()],
            'category' => ['required', Rule::in(['staff', 'management', 'customer'])],
            // Roles are given on the Roles & permissions page; a new staff or management login starts without one.
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'tenant_id' => [Rule::requiredIf($request->input('category') === 'customer'), 'nullable', 'integer'],
            'building_ids' => ['nullable', 'array'],
            'building_ids.*' => ['integer', Rule::exists('core_buildings', 'id')],
            'property_ids' => ['nullable', 'array'],
            'property_ids.*' => ['integer', Rule::exists('core_properties', 'id')->whereNull('deleted_at')],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $roles = array_values($data['roles'] ?? []);
        if ($data['category'] === 'customer' && $roles === []) {
            $roles = ['customer_role'];
        }
        $data['roles'] = $roles;
        if ($roles !== []) {
            $this->guardOwnerRole($request, $roles);
            $this->guardCategoryRoles($data['category'], $roles);
        }

        $tenant = null;
        $buildingIds = $data['building_ids'] ?? [];
        $propertyIds = $data['property_ids'] ?? null;
        if ($data['category'] === 'customer') {
            $tenant = $this->customerTenant($data['tenant_id'] ?? null);
            $buildingIds = $this->tenantBuildingIds($tenant);
            $propertyIds = null;
        }

        $user = DB::transaction(function () use ($data, $tenant, $buildingIds, $propertyIds, $request) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
            ]);
            $user->forceFill([
                'email_verified_at' => now(),
                'user_type' => $this->userTypeFor($data['category'], $data['roles']),
                'category' => $data['category'],
            ])->save();
            $user->syncRoles($data['roles']);
            if ($propertyIds !== null) {
                $this->syncAccessFromProperties($user, $propertyIds);
            } else {
                $user->buildings()->sync($buildingIds);
                $this->syncPropertyAccess($user, $buildingIds);
            }
            $this->storeAvatar($user, $request->file('avatar'));

            if ($tenant) {
                $tenant->forceFill(['user_id' => $user->id])->save();
            }

            return $user;
        });

        return back()->with('success', 'User created.');
    }

    /** Name, e-mail, phone and profile picture. Passwords are changed only by an owner. */
    public function updateDetails(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('users', 'phone')->ignore($user->id)],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        $user->fill(['name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null]);
        $user->save();

        if ($request->boolean('remove_avatar')) {
            $this->clearAvatar($user);
        } else {
            $this->storeAvatar($user, $request->file('avatar'));
        }

        return back()->with('success', 'User updated.');
    }

    /** Only an owner may set a new password for an existing login. */
    public function updatePassword(Request $request, User $user): RedirectResponse
    {
        abort_unless($this->access->isOwner($request->user()), 403, 'Only an owner can change a user password.');

        $data = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user->password = $data['password'];   // hashed by the model cast
        $user->save();

        if (! $user->is($request->user()) && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        return back()->with('success', 'Password updated.');
    }

    /** Serve a user's profile picture (legacy private uploads). */
    public function avatar(User $user): HttpResponse
    {
        abort_unless($user->avatar_path, 404);

        if (Storage::disk('public')->exists($user->avatar_path)) {
            return response()->file(Storage::disk('public')->path($user->avatar_path));
        }

        abort_unless(Storage::disk('local')->exists($user->avatar_path), 404);

        return response()->file(Storage::disk('local')->path($user->avatar_path));
    }

    private function storeAvatar(User $user, ?UploadedFile $file): void
    {
        if (! $file) {
            return;
        }

        $this->clearAvatar($user);
        $user->forceFill(['avatar_path' => $file->store('avatars', 'public')])->save();
    }

    private function clearAvatar(User $user): void
    {
        if (! $user->avatar_path) {
            return;
        }

        Storage::disk('public')->delete($user->avatar_path);
        Storage::disk('local')->delete($user->avatar_path);
        $user->forceFill(['avatar_path' => null])->save();
    }

    public function updateBuildings(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);

        $data = $request->validate($request->has('property_ids') ? [
            'property_ids' => ['present', 'array'],
            'property_ids.*' => ['integer', Rule::exists('core_properties', 'id')->whereNull('deleted_at')],
        ] : [
            'building_ids' => ['present', 'array'],
            'building_ids.*' => ['integer', Rule::exists('core_buildings', 'id')],
        ]);

        DB::transaction(function () use ($user, $data) {
            if (array_key_exists('property_ids', $data)) {
                $this->syncAccessFromProperties($user, $data['property_ids']);
            } else {
                $user->buildings()->sync($data['building_ids']);
                $this->syncPropertyAccess($user, $data['building_ids']);
            }
        });

        return back()->with('success', 'Property access updated.');
    }

    /** Change Staff / Management / Customer. Only moving to or from Customer touches the roles. */
    public function updateCategory(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);

        $data = $request->validate([
            'category' => ['required', Rule::in(['staff', 'management', 'customer'])],
            'tenant_id' => ['nullable', 'integer'],
        ]);

        $from = $user->categoryName();
        $to = $data['category'];
        $crossesCustomer = ($from === 'customer') !== ($to === 'customer');

        if ($crossesCustomer) {
            abort_unless($request->user()->can('core.users.change_roles'), 403);
            if ($to === 'customer' && ($this->access->isOwner($user) || $user->is($request->user()))) {
                throw ValidationException::withMessages(['category' => 'This login cannot be changed to a customer.']);
            }
        }

        $linked = Schema::hasTable('rental_tenants') ? Tenant::query()->where('user_id', $user->id)->first() : null;
        $tenant = null;
        if ($to === 'customer' && ($from !== 'customer' || ! empty($data['tenant_id']))) {
            if ($linked && (int) ($data['tenant_id'] ?? $linked->id) === (int) $linked->id) {
                $tenant = $linked;
            } else {
                $tenant = $this->customerTenant($data['tenant_id'] ?? null);
            }
        }

        DB::transaction(function () use ($user, $from, $to, $tenant, $linked) {
            if ($to === 'customer' && $tenant) {
                if ($from !== 'customer') {
                    $user->syncRoles(['customer_role']);
                    // Personal extras from the earlier job must not follow into a tenant login.
                    $this->access->saveOverrides($user, [], []);
                    $user->syncPermissions([]);
                }
                if ($linked && ! $linked->is($tenant)) {
                    $linked->forceFill(['user_id' => null])->save();
                }
                $tenant->forceFill(['user_id' => $user->id])->save();
                $buildingIds = $this->tenantBuildingIds($tenant);
                $user->buildings()->sync($buildingIds);
                $this->syncPropertyAccess($user, $buildingIds);
                $user->forceFill(['user_type' => 'tenant']);
            } elseif ($from === 'customer' && $to !== 'customer') {
                $user->syncRoles([]);
                Tenant::withTrashed()->where('user_id', $user->id)->get()->each(fn (Tenant $t) => $t->forceFill(['user_id' => null])->save());
                $this->syncAccessFromProperties($user, []);
                $user->forceFill(['user_type' => 'staff']);
            }

            $user->forceFill(['category' => $to])->save();
        });

        return back()->with('success', 'Category updated.');
    }

    /** Only someone with the owner role may delete a login. */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($this->access->isOwner($request->user()), 403, 'Only an owner can delete a user.');

        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot delete your own login.');
        }
        if (in_array((int) $user->id, app(ApprovalService::class)->allApprovalPersonIds(), true)) {
            return back()->with('error', 'This user is in the approval chain. Remove them from it first.');
        }

        $avatar = $user->avatar_path;
        try {
            DB::transaction(function () use ($user) {
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
                $user->delete();
            });
        } catch (QueryException $e) {
            if (! str_starts_with((string) $e->getCode(), '23')) {
                throw $e;
            }

            return back()->with('error', 'This user is linked to records such as petty cash or budget revisions and cannot be deleted. Make the user inactive instead.');
        }

        if ($avatar) {
            Storage::disk('public')->delete($avatar);
            Storage::disk('local')->delete($avatar);
        }

        return back()->with('success', 'User deleted.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);

        $data = $request->validate([
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);

        $category = $user->categoryName();
        $changesRoles = array_key_exists('roles', $data);
        $data['roles'] = array_values($data['roles'] ?? $user->getRoleNames()->all());
        $data['is_active'] = $data['is_active'] ?? (bool) $user->is_active;

        if ($changesRoles) {
            $this->guardOwnerRole($request, $data['roles']);
        }
        if (in_array('customer_role', $data['roles'], true) && count($data['roles']) !== 1) {
            throw ValidationException::withMessages([
                'roles' => 'A customer login keeps only the customer role.',
            ]);
        }

        if ($user->is($request->user())) {
            // Never let an owner lock themselves out.
            $data['is_active'] = true;
            if ($user->hasRole(config('cpms.owner_role'))) {
                $data['roles'] = array_values(array_unique([...$data['roles'], config('cpms.owner_role')]));
            }
        }

        if ($changesRoles) {
            $user->syncRoles($data['roles']);
            $fromRoles = PermissionCatalog::categoryOf($data['roles']);
            if ($fromRoles === 'customer' || $category === 'customer') {
                $category = $fromRoles;
            }
            $user->forceFill(['category' => $category, 'user_type' => $this->userTypeFor($category, $data['roles'])]);
        }
        $user->forceFill(['is_active' => $data['is_active']])->save();

        return back()->with('success', 'User updated.');
    }

    /** User-wise permissions ("button permissions"): extra allow / deny on top of the roles. */
    public function permissions(Request $request, User $user): Response
    {
        $overrides = $this->access->overrides($user);

        return Inertia::render('Admin/Users/Permissions', [
            'target' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames()->values(),
                'is_owner' => $this->access->isOwner($user),
                'is_self' => $user->is($request->user()),
                'category' => $user->categoryName(),
            ],
            'assignableRoles' => self::assignableRoles($request->user()),
            'viewerIsOwner' => $this->access->isOwner($request->user()),
            'matrix' => PermissionCatalog::matrix(),
            'fromRoles' => $this->access->rolePermissions($user),
            'allow' => array_keys(array_filter($overrides, fn ($e) => $e === UserPermissionOverride::ALLOW)),
            'deny' => array_keys(array_filter($overrides, fn ($e) => $e === UserPermissionOverride::DENY)),
            'grantable' => $this->access->isOwner($request->user()) ? PermissionCatalog::all() : array_values(array_filter(PermissionCatalog::all(), fn ($p) => $request->user()->can($p))),
        ]);
    }

    public function updatePermissions(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);
        abort_if($this->access->isOwner($user), 422, 'The owner always has every permission.');
        abort_if($user->is($request->user()), 403, 'You cannot change your own permissions.');

        $data = $request->validate([
            'allow' => ['present', 'array'],
            'allow.*' => ['string', Rule::in(PermissionCatalog::all())],
            'deny' => ['present', 'array'],
            'deny.*' => ['string', Rule::in(PermissionCatalog::all())],
        ]);

        // You can hand out only what you have yourself.
        $before = $this->access->overrides($user);
        foreach ($data['allow'] as $permission) {
            if (($before[$permission] ?? null) !== UserPermissionOverride::ALLOW) {
                abort_unless($request->user()->can($permission), 403, "You do not have the permission '$permission' yourself.");
            }
        }

        $this->access->saveOverrides($user, $data['allow'], $data['deny']);

        return back()->with('success', 'User permissions saved.');
    }

    /** @return list<string> roles this person may give to a staff or management login */
    public static function assignableRoles(User $by): array
    {
        $owner = config('cpms.owner_role', 'owner');

        return Role::orderBy('name')->pluck('name')
            ->reject(fn ($r) => $r === 'customer_role' || ($r === $owner && ! $by->hasRole($owner)))
            ->values()->all();
    }

    /** Keep portfolio property ACL in step with building ACL. */
    private function syncPropertyAccess(User $user, array $buildingIds): void
    {
        $propertyIds = Building::query()->whereIn('id', $buildingIds)->whereNotNull('property_id')->pluck('property_id')->all();
        $user->properties()->sync($propertyIds);
    }

    /** Give access to these properties, and to the buildings behind them. */
    private function syncAccessFromProperties(User $user, array $propertyIds): void
    {
        $propertyIds = array_values(array_unique(array_map('intval', $propertyIds)));
        $user->properties()->sync($propertyIds);
        $user->buildings()->sync(Building::query()->whereIn('property_id', $propertyIds)->pluck('id')->all());
    }

    /** @param  list<string>  $roles */
    private function guardCategoryRoles(string $category, array $roles): void
    {
        $allowed = PermissionCatalog::rolesForCategory($category, Role::orderBy('name')->pluck('name')->all());
        if (array_diff($roles, $allowed) !== []) {
            throw ValidationException::withMessages([
                'roles' => 'Those roles do not belong to the selected category.',
            ]);
        }

        if ($category === 'customer' && array_values($roles) !== ['customer_role']) {
            throw ValidationException::withMessages([
                'roles' => 'A customer login keeps only the customer role.',
            ]);
        }
    }

    private function customerTenant(mixed $tenantId): Tenant
    {
        if (! Schema::hasTable('rental_tenants') || ! $tenantId) {
            throw ValidationException::withMessages([
                'tenant_id' => 'Pick the tenant this customer login belongs to.',
            ]);
        }

        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            throw ValidationException::withMessages([
                'tenant_id' => 'Pick the tenant this customer login belongs to.',
            ]);
        }
        if ($tenant->user_id) {
            throw ValidationException::withMessages([
                'tenant_id' => 'That tenant already has a login.',
            ]);
        }

        return $tenant;
    }

    /** @return list<int> */
    private function tenantBuildingIds(Tenant $tenant): array
    {
        if (! Schema::hasTable('rental_leases')) {
            return [];
        }

        return Lease::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', Lease::HOLDING)
            ->pluck('building_id')
            ->unique()
            ->values()
            ->all();
    }

    /** @param  list<string>  $roles */
    private function userTypeFor(string $category, array $roles): string
    {
        if ($category === 'customer') {
            return 'tenant';
        }
        if (in_array(config('cpms.owner_role'), $roles, true)) {
            return 'owner';
        }
        if ($roles === ['investor']) {
            return 'investor';
        }

        return 'staff';
    }

    /** @return array<int, string> */
    private function tenantNamesByUser(): array
    {
        if (! Schema::hasTable('rental_tenants')) {
            return [];
        }

        return Tenant::query()->whereNotNull('user_id')->pluck('name', 'user_id')->all();
    }

    /** @return list<array{id: int, name: string, phone: string|null}> */
    private function unlinkedTenants(): array
    {
        if (! Schema::hasTable('rental_tenants')) {
            return [];
        }

        return Tenant::query()
            ->whereNull('user_id')
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'phone' => $tenant->phone,
            ])
            ->all();
    }

    /** Only an owner may hand out the owner role. */
    private function guardOwnerRole(Request $request, array $roles): void
    {
        $owner = config('cpms.owner_role');

        abort_if(
            in_array($owner, $roles, true) && ! $request->user()->hasRole($owner),
            403,
            'Only an owner can assign the owner role.'
        );
    }

    /** Only an owner may change an owner. */
    private function guardOwnerUser(Request $request, User $target): void
    {
        abort_if(
            $this->access->isOwner($target) && ! $this->access->isOwner($request->user()),
            403,
            'Only an owner can change an owner.'
        );
    }
}
