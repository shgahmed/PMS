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
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\UserPermissionOverride;
use Modules\Core\Services\AccessService;
use Modules\Core\Support\PermissionCatalog;
use Spatie\Permission\Models\Role;

class UserController
{
    public function __construct(private AccessService $access) {}

    public function index(): Response
    {
        return Inertia::render('Admin/Users/Index', [
            'users' => User::query()
                ->with(['roles:id,name', 'buildings:core_buildings.id'])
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
                    'sees_all_buildings' => $u->hasAnyRole([config('cpms.owner_role'), 'general_manager']),
                    'building_ids' => $u->buildings->pluck('id')->values(),
                    'overrides_count' => $u->permission_overrides_count,
                    'last_login_at' => $u->last_login_at?->diffForHumans(),
                ]),
            'roles' => Role::orderBy('name')->pluck('name'),
            'buildings' => Building::orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30', 'unique:users,phone'],
            'password' => ['required', Password::defaults()],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'building_ids' => ['nullable', 'array'],
            'building_ids.*' => ['integer', Rule::exists('core_buildings', 'id')],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $this->guardOwnerRole($request, $data['roles']);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make($data['password']),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->syncRoles($data['roles']);
        $user->buildings()->sync($data['building_ids'] ?? []);
        $this->syncPropertyAccess($user, $data['building_ids'] ?? []);
        $this->storeAvatar($user, $request->file('avatar'));

        return back()->with('success', 'User created.');
    }

    /** Name, e-mail, phone, optional password and profile picture. */
    public function updateDetails(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('users', 'phone')->ignore($user->id)],
            'password' => ['nullable', Password::defaults()],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        $user->fill(['name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null]);
        if (! empty($data['password'])) {
            $user->password = $data['password'];   // hashed by the model cast
        }
        $user->save();

        if ($request->boolean('remove_avatar')) {
            $this->clearAvatar($user);
        } else {
            $this->storeAvatar($user, $request->file('avatar'));
        }

        return back()->with('success', 'User updated.');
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

        $data = $request->validate([
            'building_ids' => ['present', 'array'],
            'building_ids.*' => ['integer', Rule::exists('core_buildings', 'id')],
        ]);

        $user->buildings()->sync($data['building_ids']);
        $this->syncPropertyAccess($user, $data['building_ids']);

        return back()->with('success', 'Building access updated.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->guardOwnerUser($request, $user);

        $data = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'is_active' => ['required', 'boolean'],
        ]);

        $this->guardOwnerRole($request, $data['roles']);

        if ($user->is($request->user())) {
            // Never let an owner lock themselves out.
            $data['is_active'] = true;
            if ($user->hasRole(config('cpms.owner_role'))) {
                $data['roles'] = array_values(array_unique([...$data['roles'], config('cpms.owner_role')]));
            }
        }

        $user->syncRoles($data['roles']);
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
            ],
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

    /** Keep portfolio property ACL in step with building ACL. */
    private function syncPropertyAccess(User $user, array $buildingIds): void
    {
        $propertyIds = Building::query()->whereIn('id', $buildingIds)->whereNotNull('property_id')->pluck('property_id')->all();
        $user->properties()->sync($propertyIds);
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
