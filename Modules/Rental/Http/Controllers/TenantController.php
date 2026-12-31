<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\WhatsAppLink;

class TenantController
{
    public function __construct(
        private readonly WhatsAppLink $wa,
        private readonly \Modules\Core\Services\AttachedDocumentService $attachments,
        private readonly \Modules\Rental\Services\TenantDocumentService $papers,
    ) {}

    /** Work started from the list under the add form goes back there. */
    private function afterSave(Request $request, string $message): RedirectResponse
    {
        return redirect()->route($request->input('return_to') === 'create' ? 'rental.tenants.create' : 'rental.tenants.index')->with('success', $message);
    }

    private const FIELDS = [
        'name', 'category', 'business_name', 'business_type', 'authorized_person', 'designation',
        'father_name', 'spouse_name', 'nid', 'passport_no', 'phone', 'alt_phone', 'whatsapp', 'sms_opt_out', 'email',
        'permanent_address', 'present_address', 'occupation', 'workplace', 'type', 'trade_license', 'tin', 'bin',
        'vehicle_info', 'emergency_contact', 'reference_person', 'police_verification_status', 'blacklisted', 'notes',
    ];

    public function index(Request $request): Response
    {
        $tenants = Tenant::query()->withCount(['documents as pending_docs' => fn ($q) => $q->where('status', 'pending')])
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhere('nid', 'like', "%{$s}%"));
            })
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->when($request->string('category')->toString(), fn ($q, $c) => $q->where('category', $c))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        $ids = $tenants->getCollection()->pluck('id');
        $mayPapers = $this->papers->mayDownload($request->user());
        $attached = ! $request->user()->can('rental.tenants.documents') || ($mayPapers && ! $request->user()->can('rental.tenants.document_download'))
            ? collect()
            : $this->attachments->previewsFor('tenant', $ids);
        $papers = $mayPapers ? $this->papers->forTenants($ids) : collect();

        $tenants->through(function (Tenant $t) use ($attached, $papers) {
            $documents = $attached->get($t->id, []);
            foreach ($papers->get($t->id, []) as $doc) {
                $url = route('rental.tenants.documents.file', [$t->id, $doc->id], false);
                $documents[] = $this->attachments->previewRow("kyc-{$doc->id}", $doc->original_name, $doc->mime, $doc->type, $url, $url.'?download=1')
                    + ['label_key' => "enums.doc_type.{$doc->type}"];
            }

            return $t->only(['id', 'name', 'category', 'business_name', 'phone', 'nid', 'type', 'police_verification_status', 'blacklisted', 'sms_opt_out'])
                + ['pending_docs' => (int) $t->pending_docs, 'wa' => $this->wa->forTenant($t)]
                + $this->attachments->listFields($documents, route('rental.tenants.documents.download', $t->id, false));
        });

        return Inertia::render('Rental/Tenants/Index', [
            'tenants' => $tenants,
            'filters' => $request->only('search', 'type', 'category'),
            'categories' => Tenant::CATEGORIES,
            'types' => Tenant::TYPES,
            'canManage' => $request->user()->can('rental.tenants.manage'),
            'canImport' => $request->user()->can('rental.tenants.import'),
            'canExport' => $request->user()->can('rental.tenants.export'),
        ]);
    }

    public function show(Request $request, Tenant $tenant): Response
    {
        $leases = Lease::query()->where('tenant_id', $tenant->id)
            ->with(['building:id,name', 'unit:id,unit_no'])
            ->orderByDesc('id')->limit(20)->get()
            ->map(fn (Lease $l) => [
                'id' => $l->id, 'lease_no' => $l->lease_no, 'status' => $l->status,
                'building' => $l->building?->name, 'unit_no' => $l->unit?->unit_no,
                'start_date' => $l->start_date->toDateString(), 'end_date' => $l->end_date->toDateString(),
                'rent' => (float) $l->rent,
            ]);

        $openBills = Bill::query()->where('tenant_id', $tenant->id)->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->count();
        $due = (float) Bill::query()->where('tenant_id', $tenant->id)->whereIn('status', Bill::OPEN)->sum('balance');
        $openComplaints = Complaint::query()->where('tenant_id', $tenant->id)->whereIn('status', Complaint::ACTIVE)->count();
        $pendingDocs = $tenant->documents()->where('status', 'pending')->count();

        return Inertia::render('Rental/Tenants/Show', [
            'tenant' => $tenant->only(['id', 'name', 'category', 'business_name', 'phone', 'alt_phone', 'whatsapp', 'email', 'nid', 'type', 'police_verification_status', 'blacklisted', 'sms_opt_out', 'notes'])
                + ['wa' => $this->wa->forTenant($tenant)],
            'leases' => $leases,
            'stats' => [
                'open_bills' => $openBills,
                'due' => $due,
                'open_complaints' => $openComplaints,
                'pending_docs' => $pendingDocs,
            ],
            'canManage' => $request->user()->can('rental.tenants.manage'),
            'documents' => $this->attachments->list('tenant', $tenant->id),
            'documentTypes' => $this->attachments->types(),
            'attachmentOwner' => 'tenant',
            'attachmentId' => $tenant->id,
            'canUploadDocuments' => $request->user()->can('rental.tenants.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Tenants/Form', [
            'tenant' => null,
            'options' => $this->options(),
            'documentTypes' => $this->attachments->types(),
            'saved' => $request->user()->can('rental.tenants.view')
                ? Tenant::query()->latest('id')->get(['id', 'name', 'business_name', 'phone', 'nid', 'category', 'type', 'police_verification_status'])
                : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$data, $members] = $this->validated($request);
        $documents = $this->attachments->validated($request);

        $tenant = DB::transaction(function () use ($data, $members, $documents, $request) {
            $tenant = Tenant::create($data);
            $tenant->familyMembers()->createMany($members);
            $this->attachments->store('tenant', $tenant->id, $documents, $request->user());

            return $tenant;
        });

        return $this->afterSave($request, 'Tenant created.');
    }

    public function edit(Request $request, Tenant $tenant): Response
    {
        return Inertia::render('Rental/Tenants/Form', [
            'tenant' => $tenant->only(['id', ...self::FIELDS]) + [
                'family_members' => $tenant->familyMembers()->get(['name', 'relation', 'age', 'nid']),
            ],
            'options' => $this->options(),
            'documentTypes' => $this->attachments->types(),
            'documents' => $this->attachments->list('tenant', $tenant->id),
            'returnTo' => $request->query('return_to') === 'create' ? 'create' : null,
        ]);
    }

    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        [$data, $members] = $this->validated($request, $tenant);
        $documents = $this->attachments->validated($request);

        DB::transaction(function () use ($tenant, $data, $members, $documents, $request) {
            $tenant->update($data);
            $tenant->familyMembers()->delete();
            $tenant->familyMembers()->createMany($members);
            $this->attachments->store('tenant', $tenant->id, $documents, $request->user());
        });

        return $this->afterSave($request, 'Tenant updated.');
    }

    public function destroy(Request $request, Tenant $tenant): RedirectResponse
    {
        if (Lease::where('tenant_id', $tenant->id)->whereIn('status', Lease::HOLDING)->exists()) {
            return back()->with('error', 'This tenant has an active lease and cannot be deleted.');
        }

        $tenant->delete();

        return $this->afterSave($request, 'Tenant deleted.');
    }

    private function options(): array
    {
        return [
            'categories' => Tenant::CATEGORIES,
            'typesByCategory' => Tenant::TYPES_BY_CATEGORY,
            'types' => Tenant::TYPES,
            'police' => Tenant::POLICE_STATUSES,
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function validated(Request $request, ?Tenant $tenant = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['sometimes', Rule::in(Tenant::CATEGORIES)],
            'business_name' => ['nullable', 'string', 'max:150'],
            'business_type' => ['nullable', 'string', 'max:100'],
            'authorized_person' => ['nullable', 'string', 'max:150'],
            'designation' => ['nullable', 'string', 'max:100'],
            'father_name' => ['nullable', 'string', 'max:150'],
            'spouse_name' => ['nullable', 'string', 'max:150'],
            'nid' => ['nullable', 'string', 'max:30'],
            'passport_no' => ['nullable', 'string', 'max:30'],
            'phone' => [
                'required', 'string', 'max:30',
                Rule::unique('rental_tenants', 'phone')->ignore($tenant?->id)->whereNull('deleted_at'),
            ],
            'alt_phone' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'sms_opt_out' => ['sometimes', 'boolean'],
            'email' => ['nullable', 'email', 'max:150'],
            'permanent_address' => ['nullable', 'string', 'max:255'],
            'present_address' => ['nullable', 'string', 'max:255'],
            'occupation' => ['nullable', 'string', 'max:100'],
            'workplace' => ['nullable', 'string', 'max:150'],
            'type' => ['required', Rule::in(Tenant::TYPES)],
            'trade_license' => ['nullable', 'string', 'max:50'],
            'tin' => ['nullable', 'string', 'max:30'],
            'bin' => ['nullable', 'string', 'max:30'],
            'vehicle_info' => ['nullable', 'string', 'max:150'],
            'emergency_contact' => ['nullable', 'string', 'max:200'],
            'reference_person' => ['nullable', 'string', 'max:200'],
            'police_verification_status' => ['required', Rule::in(Tenant::POLICE_STATUSES)],
            'blacklisted' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'family_members' => ['nullable', 'array', 'max:30'],
            'family_members.*.name' => ['required', 'string', 'max:150'],
            'family_members.*.relation' => ['nullable', 'string', 'max:40'],
            'family_members.*.age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'family_members.*.nid' => ['nullable', 'string', 'max:30'],
        ]);

        // The type has to fit the category; details of the other kind of tenant are dropped.
        $validated['category'] ??= in_array($validated['type'], ['corporate', 'business'], true) ? 'commercial' : 'residential';
        if (! in_array($validated['type'], Tenant::TYPES_BY_CATEGORY[$validated['category']], true)) {
            throw ValidationException::withMessages(['type' => 'This type does not fit the category.']);
        }
        $drop = match ($validated['category']) {
            'residential' => Tenant::COMMERCIAL_FIELDS,
            'commercial' => [...Tenant::RESIDENTIAL_FIELDS, 'family_members'],
            default => [],
        };
        foreach ($drop as $field) {
            $validated[$field] = $field === 'family_members' ? [] : null;
        }

        $members = collect($validated['family_members'] ?? [])
            ->map(fn ($m) => [
                'name' => $m['name'],
                'relation' => $m['relation'] ?? null,
                'age' => $m['age'] ?? null,
                'nid' => $m['nid'] ?? null,
            ])->values()->all();

        unset($validated['family_members']);

        return [$validated, $members];
    }
}
