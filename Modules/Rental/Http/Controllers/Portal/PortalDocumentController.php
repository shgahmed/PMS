<?php

namespace Modules\Rental\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\TenantDocument;
use Modules\Rental\Services\TenantDocumentService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The tenant's own papers. Every query starts from the logged-in tenant. */
class PortalDocumentController extends Controller
{
    public function __construct(private readonly TenantDocumentService $docs) {}

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return Auth::guard('tenant')->user();
    }

    private function mine(TenantDocument $document): TenantDocument
    {
        abort_unless($document->tenant_id === $this->tenant()->id, 404);

        return $document;
    }

    public function index(): Response
    {
        return Inertia::render('Portal/Documents', [
            'documents' => TenantDocument::query()->where('tenant_id', $this->tenant()->id)->latest('id')->get()
                ->map(fn (TenantDocument $d) => [
                    'id' => $d->id, 'type' => $d->type, 'title' => $d->title, 'original_name' => $d->original_name, 'size' => $d->size,
                    'status' => $d->status, 'is_image' => $d->isImage(), 'review_note' => $d->status === 'rejected' ? $d->review_note : null,
                    'at' => $d->created_at->format('Y-m-d'), 'can_delete' => $d->status !== 'verified',
                ]),
            'types' => TenantDocument::TYPES,
            'maxMb' => TenantDocument::MAX_KB / 1024,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(TenantDocument::TYPES)],
            'title' => ['nullable', 'string', 'max:150'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.TenantDocument::MAX_KB],
        ]);

        $this->docs->store($this->tenant(), $request->file('file'), $data['type'], $data['title'] ?? null, null);

        return back()->with('success', 'Thank you. We received your file and will check it.');
    }

    public function file(TenantDocument $document): BinaryFileResponse
    {
        return $this->docs->file($this->mine($document));
    }

    /** A file that staff have accepted stays: it is part of the tenant's record. */
    public function destroy(TenantDocument $document): RedirectResponse
    {
        $document = $this->mine($document);
        abort_if($document->status === 'verified', 403);

        $this->docs->delete($document);

        return back()->with('success', 'File deleted.');
    }
}
