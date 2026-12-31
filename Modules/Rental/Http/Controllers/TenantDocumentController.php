<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Services\AttachedDocumentService;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\TenantDocument;
use Modules\Rental\Services\TenantDocumentService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Staff side of a tenant's papers: see, add, accept / refuse what the tenant sent, remove. */
class TenantDocumentController extends Controller
{
    public function __construct(private readonly TenantDocumentService $docs) {}

    public function index(Request $request, Tenant $tenant): Response
    {
        return Inertia::render('Rental/Tenants/Documents', [
            'tenant' => $tenant->only(['id', 'name', 'phone']),
            'documents' => TenantDocument::query()->where('tenant_id', $tenant->id)->with(['uploader:id,name', 'reviewer:id,name'])
                ->orderByRaw("case status when 'pending' then 0 when 'rejected' then 1 else 2 end")->latest('id')->get()
                ->map(fn (TenantDocument $d) => [
                    'id' => $d->id, 'type' => $d->type, 'title' => $d->title, 'original_name' => $d->original_name, 'mime' => $d->mime,
                    'size' => $d->size, 'status' => $d->status, 'source' => $d->source, 'is_image' => $d->isImage(),
                    'by' => $d->source === 'tenant' ? null : $d->uploader?->name, 'reviewer' => $d->reviewer?->name,
                    'review_note' => $d->review_note, 'at' => $d->created_at->format('Y-m-d H:i'),
                ]),
            'types' => TenantDocument::TYPES,
            'maxMb' => TenantDocument::MAX_KB / 1024,
            'canManage' => $request->user()->can('rental.tenants.manage'),
        ]);
    }

    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(TenantDocument::TYPES)],
            'title' => ['nullable', 'string', 'max:150'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.TenantDocument::MAX_KB],
        ]);

        $this->docs->store($tenant, $request->file('file'), $data['type'], $data['title'] ?? null, $request->user());

        return back()->with('success', 'Document saved.');
    }

    public function verify(Request $request, Tenant $tenant, TenantDocument $document): RedirectResponse
    {
        $this->docs->verify($this->own($tenant, $document), $request->user());

        return back()->with('success', 'Document accepted.');
    }

    public function reject(Request $request, Tenant $tenant, TenantDocument $document): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:250']]);
        $this->docs->reject($this->own($tenant, $document), $request->user(), $data['note']);

        return back()->with('success', 'Document refused. The tenant can see your note.');
    }

    public function destroy(Tenant $tenant, TenantDocument $document): RedirectResponse
    {
        $this->docs->delete($this->own($tenant, $document));

        return back()->with('success', 'Document deleted.');
    }

    public function file(Request $request, Tenant $tenant, TenantDocument $document, AttachedDocumentService $attachments): BinaryFileResponse
    {
        $document = $this->own($tenant, $document);

        return $request->boolean('download')
            ? $attachments->download($document->path, $document->original_name, $document->mime)
            : $this->docs->file($document);
    }

    /** Everything the tenant list shows for one tenant, in a single zip. Each kind needs its own permission. */
    public function download(Request $request, Tenant $tenant, AttachedDocumentService $attachments): BinaryFileResponse
    {
        $attached = $request->user()->can('rental.tenants.documents') && $request->user()->can('rental.tenants.document_download');
        $papers = $this->docs->mayDownload($request->user());
        abort_unless($attached || $papers, 403);

        return $attachments->zip('tenant', $tenant->id, $tenant->name, $papers ? $this->docs->forTenants([$tenant->id])->get($tenant->id, []) : [], $attached);
    }

    /** The document must belong to the tenant in the address, so an id cannot be borrowed across tenants. */
    private function own(Tenant $tenant, TenantDocument $document): TenantDocument
    {
        abort_unless($document->tenant_id === $tenant->id, 404);

        return $document;
    }
}
