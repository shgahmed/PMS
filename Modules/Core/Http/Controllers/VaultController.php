<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\VaultVersion;
use Modules\Core\Services\AttachedDocumentService;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Services\VaultService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The document vault: deeds, licences, insurance, certificates ... with expiry dates and version history. */
class VaultController extends Controller
{
    public function __construct(
        private readonly VaultService $vault,
        private readonly MasterDataService $master,
        private readonly AttachedDocumentService $attachments,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $categories = $this->master->codes(MasterItem::TYPE_DOCUMENT_CATEGORY);
        $filters = $request->validate([
            'building_id' => ['nullable', 'string', 'max:20'],
            'category' => ['nullable', Rule::in($categories)],
            'group' => ['nullable', Rule::in(VaultDocument::groupKeys())],
            'state' => ['nullable', Rule::in(['attention', 'expired', 'expiring', 'valid', 'none'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $base = VaultDocument::query()->visibleTo($user)
            ->when($filters['building_id'] ?? null, function ($q, $b) {
                $b === 'head_office' ? $q->whereNull('building_id') : $q->where('building_id', (int) $b);
            });

        // The summary follows the chosen building only, so every group stays visible while one is open.
        $summary = array_fill_keys(VaultDocument::groupKeys(), ['total' => 0, 'attention' => 0, 'fees' => 0.0]);
        foreach ((clone $base)->get(['id', 'category', 'expires_on', 'remind_days', 'renewal_fee']) as $d) {
            $key = VaultDocument::groupOf((string) $d->category);
            $summary[$key]['total']++;
            $summary[$key]['attention'] += in_array($d->state(), ['expired', 'expiring'], true) ? 1 : 0;
            $summary[$key]['fees'] += (float) ($d->renewal_fee ?? 0);
        }

        $docs = $base->with(['building:id,name', 'current'])
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($filters['group'] ?? null, function ($q, $g) {
                $g === VaultDocument::OTHER_GROUP
                    ? $q->whereNotIn('category', array_merge(...array_values(VaultDocument::GROUPS)))
                    : $q->whereIn('category', VaultDocument::GROUPS[$g]);
            })
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('title', 'like', "%{$s}%")->orWhere('reference_no', 'like', "%{$s}%")))
            ->orderByRaw('expires_on is null')->orderBy('expires_on')->orderBy('title')
            ->limit(500)->get();

        $rows = $docs->map(fn (VaultDocument $d) => $this->row($d) + ['file' => $d->current ? $this->preview($d, $d->current) : null]);
        $counts = $rows->countBy('state');

        if ($state = $filters['state'] ?? null) {
            $rows = $rows->filter(fn ($r) => $state === 'attention' ? in_array($r['state'], ['expired', 'expiring'], true) : $r['state'] === $state);
        }

        return Inertia::render('Core/Vault/Index', [
            'documents' => $rows->values(),
            'counts' => ['expired' => $counts['expired'] ?? 0, 'expiring' => $counts['expiring'] ?? 0, 'valid' => $counts['valid'] ?? 0, 'none' => $counts['none'] ?? 0],
            'filters' => [
                'building_id' => $filters['building_id'] ?? '',
                'category' => $filters['category'] ?? '',
                'group' => $filters['group'] ?? '',
                'state' => $filters['state'] ?? '',
                'q' => $filters['q'] ?? '',
            ],
            'categories' => $this->master->options(MasterItem::TYPE_DOCUMENT_CATEGORY),
            'groups' => collect($summary)->map(fn ($s, $key) => ['key' => $key, 'categories' => VaultDocument::GROUPS[$key] ?? []] + $s)->values(),
            'warnDays' => (int) config('cpms.documents.warn_days', 30),
            'buildings' => Building::query()->visibleTo($user)->orderBy('name')->get(['core_buildings.id', 'name']),
            'headOffice' => Building::seesAll($user),
            'canManage' => $user->can('core.vault.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Vault/Form', ['document' => null] + $this->formData($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules() + ['file' => ['required', 'file', 'mimes:'.VaultDocument::MIMES, 'max:'.VaultDocument::MAX_KB]]);
        $file = $request->file('file');
        unset($data['file']);

        $doc = $this->vault->create($data, $file, $request->user());

        return redirect()->route('core.vault.show', $doc)->with('success', 'Document saved.');
    }

    public function show(Request $request, VaultDocument $document): Response
    {
        $document = $this->visible($request, $document)->load(['building:id,name', 'creator:id,name', 'versions.uploader:id,name']);

        return Inertia::render('Core/Vault/Show', [
            'document' => $this->row($document) + [
                'notes' => $document->notes, 'confidential' => $document->confidential, 'remind_days' => $document->remind_days,
                'renewal_fee' => $document->renewal_fee !== null ? (float) $document->renewal_fee : null,
                'last_fee_paid_on' => $document->last_fee_paid_on?->toDateString(),
                'fee_notes' => $document->fee_notes,
                'created_by' => $document->creator?->name, 'created_at' => $document->created_at->format('Y-m-d'),
            ],
            'versions' => $document->versions->map(fn (VaultVersion $v) => [
                'id' => $v->id, 'version_no' => $v->version_no, 'original_name' => $v->original_name, 'mime' => $v->mime, 'size' => $v->size,
                'note' => $v->note, 'by' => $v->uploader?->name, 'at' => $v->created_at->format('Y-m-d H:i'), 'opens' => $v->opensInBrowser(),
                'file' => $this->preview($document, $v),
            ])->values(),
            'maxMb' => VaultDocument::MAX_KB / 1024,
            'canManage' => $request->user()->can('core.vault.manage'),
        ]);
    }

    public function edit(Request $request, VaultDocument $document): Response
    {
        $document = $this->visible($request, $document);

        return Inertia::render('Core/Vault/Form', [
            'document' => $document->only(['id', 'building_id', 'category', 'title', 'reference_no', 'remind_days', 'confidential', 'notes', 'fee_notes'])
                + [
                    'issued_on' => $document->issued_on?->toDateString(),
                    'expires_on' => $document->expires_on?->toDateString(),
                    'renewal_fee' => $document->renewal_fee !== null ? (string) $document->renewal_fee : '',
                    'last_fee_paid_on' => $document->last_fee_paid_on?->toDateString(),
                ],
        ] + $this->formData($request));
    }

    public function update(Request $request, VaultDocument $document): RedirectResponse
    {
        $document = $this->visible($request, $document);
        $this->vault->update($document, $request->validate($this->rules()), $request->user());

        return redirect()->route('core.vault.show', $document)->with('success', 'Document updated.');
    }

    public function version(Request $request, VaultDocument $document): RedirectResponse
    {
        $document = $this->visible($request, $document);
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:'.VaultDocument::MIMES, 'max:'.VaultDocument::MAX_KB],
            'note' => ['nullable', 'string', 'max:250'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            'renewal_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'last_fee_paid_on' => ['nullable', 'date'],
            'fee_notes' => ['nullable', 'string', 'max:250'],
        ]);

        $this->vault->addVersion(
            $document,
            $request->file('file'),
            $request->user(),
            $data['note'] ?? null,
            $data['issued_on'] ?? null,
            $data['expires_on'] ?? null,
            isset($data['renewal_fee']) && $data['renewal_fee'] !== '' ? (float) $data['renewal_fee'] : null,
            $data['last_fee_paid_on'] ?? null,
            $data['fee_notes'] ?? null,
        );

        return back()->with('success', 'New version saved.');
    }

    public function destroy(Request $request, VaultDocument $document): RedirectResponse
    {
        $this->vault->delete($this->visible($request, $document));

        return redirect()->route('core.vault.index')->with('success', 'Document deleted.');
    }

    public function file(Request $request, VaultDocument $document, VaultVersion $version): BinaryFileResponse
    {
        $this->visible($request, $document);
        abort_unless($version->document_id === $document->id, 404);

        return $request->boolean('download')
            ? $this->attachments->download($version->path, $version->original_name, $version->mime)
            : $this->vault->file($version);
    }

    /** What the view and download buttons of one file need. */
    private function preview(VaultDocument $document, VaultVersion $version): array
    {
        $url = route('core.vault.file', [$document->id, $version->id], false);

        return $this->attachments->previewRow($version->id, $version->original_name, $version->mime, $document->category, $url, $url.'?download=1');
    }

    /** A paper the person may not see does not exist for him. */
    private function visible(Request $request, VaultDocument $document): VaultDocument
    {
        abort_unless(VaultDocument::query()->visibleTo($request->user())->whereKey($document->id)->exists(), 404);

        return $document;
    }

    /** @return array<string, mixed> */
    private function row(VaultDocument $d): array
    {
        $current = $d->relationLoaded('current') ? $d->current : $d->versions()->first();

        return [
            'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'reference_no' => $d->reference_no,
            'building_id' => $d->building_id, 'building' => $d->building?->name,
            'issued_on' => $d->issued_on?->toDateString(), 'expires_on' => $d->expires_on?->toDateString(),
            'days_left' => $d->expires_on ? (int) today()->diffInDays($d->expires_on, false) : null,
            'state' => $d->state(), 'confidential' => $d->confidential,
            'renewal_fee' => $d->renewal_fee !== null ? (float) $d->renewal_fee : null,
            'last_fee_paid_on' => $d->last_fee_paid_on?->toDateString(),
            'version_no' => $current?->version_no, 'current_version_id' => $current?->id,
        ];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'category' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_DOCUMENT_CATEGORY))],
            'title' => ['required', 'string', 'max:150'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            'remind_days' => ['required', 'integer', 'between:0,365'],
            'renewal_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'last_fee_paid_on' => ['nullable', 'date'],
            'fee_notes' => ['nullable', 'string', 'max:250'],
            'confidential' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    private function formData(Request $request): array
    {
        return [
            'categories' => $this->master->options(MasterItem::TYPE_DOCUMENT_CATEGORY),
            'buildings' => Building::query()->visibleTo($request->user())->orderBy('name')->get(['core_buildings.id', 'name']),
            'headOffice' => Building::seesAll($request->user()),
            'maxMb' => VaultDocument::MAX_KB / 1024,
            'mimes' => VaultDocument::MIMES,
        ];
    }
}
