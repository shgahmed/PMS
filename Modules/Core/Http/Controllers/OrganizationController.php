<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ApprovalService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Org profile + searchable Approval Matrix (min 2 persons + e-signatures). */
class OrganizationController
{
    public function __construct(private readonly ApprovalService $approvals) {}

    public function index(): Response
    {
        $org = Organization::current();
        $users = User::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'email', 'signature_path'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'has_signature' => (bool) $u->signature_path,
                'signature_url' => $u->signature_path ? route('admin.organization.signature', $u->id) : null,
            ]);

        return Inertia::render('Admin/Organization/Index', [
            'organization' => [
                'name' => $org->name,
                'phone' => $org->phone,
                'email' => $org->email,
                'address' => $org->address,
                'tax_id' => $org->tax_id,
            ],
            'matrix' => $this->approvals->matrixForForm(),
            'users' => $users,
            'max_persons' => ApprovalService::MAX_PERSONS,
            'min_persons' => ApprovalService::MIN_PERSONS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $org = Organization::current();
        $types = collect($this->approvals->operations())->pluck('type')->all();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'address' => ['nullable', 'string', 'max:500'],
            'tax_id' => ['nullable', 'string', 'max:60'],
            'matrix' => ['nullable', 'array'],
            'matrix.*.type' => ['required', 'string', Rule::in($types)],
            'matrix.*.enabled' => ['nullable', 'boolean'],
            'matrix.*.persons' => ['nullable', 'array', 'max:'.ApprovalService::MAX_PERSONS],
            'matrix.*.persons.*.user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'signatures' => ['nullable', 'array'],
            'signatures.*' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $org->update([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null,
            'tax_id' => $data['tax_id'] ?? null,
        ]);

        foreach ($request->file('signatures', []) as $userId => $file) {
            if (! $file) {
                continue;
            }
            $user = User::query()->where('is_active', true)->find((int) $userId);
            if (! $user) {
                continue;
            }
            if ($user->signature_path) {
                Storage::disk('local')->delete($user->signature_path);
            }
            $user->forceFill(['signature_path' => $file->store('signatures', 'local')])->save();
        }

        $this->approvals->saveMatrix($data['matrix'] ?? []);

        return back()->with('success', 'Organization settings saved.');
    }

    /** Serve an authority's e-signature (staff with settings or approvals access). */
    public function signature(Request $request, User $user): BinaryFileResponse
    {
        $actor = $request->user();
        abort_unless(
            $actor && (
                $actor->can('core.settings.manage')
                || $actor->can('core.approvals.decide')
                || $this->approvals->canAccessInbox($actor)
                || (int) $actor->id === (int) $user->id
            ),
            403
        );
        abort_unless($user->signature_path && Storage::disk('local')->exists($user->signature_path), 404);

        return response()->file(Storage::disk('local')->path($user->signature_path));
    }
}
