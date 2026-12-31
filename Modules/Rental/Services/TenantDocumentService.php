<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Modules\Core\Models\Building;
use Modules\Core\Notifications\Alert;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\TenantDocument;

class TenantDocumentService
{
    /** All documents of one tenant. */
    public const MAX_PER_TENANT = 40;

    /** Uploaded by the tenant and not yet looked at: stops a flood. */
    public const MAX_WAITING = 10;

    /**
     * @param  User|null  $by  the staff member; null = the tenant did it from the portal (then it waits for a check)
     */
    public function store(Tenant $tenant, UploadedFile $file, string $type, ?string $title, ?User $by = null): TenantDocument
    {
        $count = TenantDocument::where('tenant_id', $tenant->id)->count();
        if ($count >= self::MAX_PER_TENANT) {
            throw ValidationException::withMessages(['file' => 'Too many documents for this tenant. Delete some first.']);
        }
        if ($by === null && TenantDocument::where('tenant_id', $tenant->id)->where('status', 'pending')->count() >= self::MAX_WAITING) {
            throw ValidationException::withMessages(['file' => 'Please wait until the files you already sent are checked.']);
        }

        $doc = TenantDocument::create([
            'tenant_id' => $tenant->id,
            'type' => $type,
            'title' => $title !== null && trim($title) !== '' ? trim($title) : null,
            'path' => $file->store("tenant-docs/{$tenant->id}", 'local'),
            'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
            'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size' => (int) $file->getSize(),
            'status' => $by ? 'verified' : 'pending',
            'source' => $by ? 'staff' : 'tenant',
            'uploaded_by' => $by?->id,
            'reviewed_by' => $by?->id,
            'reviewed_at' => $by ? now() : null,
        ]);

        if ($by === null) {
            $this->tellStaff($tenant, $doc);
        }

        return $doc;
    }

    public function verify(TenantDocument $doc, User $by): TenantDocument
    {
        $doc->update(['status' => 'verified', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => null]);

        return $doc;
    }

    public function reject(TenantDocument $doc, User $by, string $note): TenantDocument
    {
        $doc->update(['status' => 'rejected', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => mb_substr($note, 0, 250)]);

        return $doc;
    }

    public function delete(TenantDocument $doc): void
    {
        $path = $doc->path;
        $doc->delete();
        Storage::disk('local')->delete($path);
    }

    public function mayDownload(User $user): bool
    {
        return $user->can('rental.tenants.kyc_documents') && $user->can('rental.tenants.kyc_download');
    }

    /** Papers of several tenants for the tenant list, grouped by tenant. Refused files stay out. */
    public function forTenants(iterable $tenantIds): \Illuminate\Support\Collection
    {
        return TenantDocument::query()->whereIn('tenant_id', collect($tenantIds)->all())
            ->where('status', '!=', 'rejected')->orderBy('id')->get()->groupBy('tenant_id');
    }

    /** The file itself, shown in the browser. Callers must have checked who may see it. */
    public function file(TenantDocument $doc): BinaryFileResponse
    {
        abort_unless(Storage::disk('local')->exists($doc->path), 404);

        return response()->file(Storage::disk('local')->path($doc->path), [
            'Content-Type' => $doc->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '_', $doc->original_name).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Staff who can manage tenants and see one of the tenant's buildings (or see everything) hear about it. */
    private function tellStaff(Tenant $tenant, TenantDocument $doc): void
    {
        $buildingIds = Lease::query()->where('tenant_id', $tenant->id)->whereIn('status', Lease::HOLDING)->pluck('building_id')->unique();

        User::query()->where('is_active', true)->get()
            ->filter(fn (User $u) => $u->can('rental.tenants.manage')
                && (Building::seesAll($u) || ($buildingIds->isNotEmpty() && Building::query()->visibleTo($u)->whereIn('core_buildings.id', $buildingIds)->exists())))
            ->each(fn (User $u) => $u->notify(new Alert(
                'tenant_document', 'warn', ['tenant' => $tenant->name], route('rental.tenants.documents.index', $tenant),
                "tenant_document:{$doc->id}", $buildingIds->first(),
            )));
    }
}
