<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Support\Money;

class VendorController
{
    public function __construct(private readonly MasterDataService $master) {}
    private const FIELDS = ['name', 'type', 'contact_person', 'phone', 'email', 'address', 'tin', 'bin', 'trade_license', 'nid', 'is_active', 'notes'];

    public function index(Request $request): Response
    {
        $vendors = Vendor::query()
            ->withCount(['expenses as expense_count' => fn ($q) => $q->where('status', 'approved')])
            ->withSum(['expenses as expense_total' => fn ($q) => $q->where('status', 'approved')], 'amount')
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")->orWhere('contact_person', 'like', "%{$s}%"));
            })
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->orderBy('name')
            ->paginate(20)->withQueryString()
            ->through(fn (Vendor $v) => $v->only(['id', 'name', 'type', 'contact_person', 'phone', 'is_active', 'expense_count']) + [
                'expense_total' => Money::fmt(Money::cents($v->expense_total)),
            ]);

        return Inertia::render('Core/Vendors/Index', [
            'vendors' => $vendors,
            'filters' => $request->only('search', 'type'),
            'types' => $this->master->codes(MasterItem::TYPE_VENDOR_TYPE),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Core/Vendors/Form', ['vendor' => null, 'types' => $this->master->codes(MasterItem::TYPE_VENDOR_TYPE)]);
    }

    public function store(Request $request): RedirectResponse
    {
        Vendor::create($this->validated($request));

        return redirect()->route('core.vendors.index')->with('success', 'Vendor created.');
    }

    public function edit(Vendor $vendor): Response
    {
        return Inertia::render('Core/Vendors/Form', ['vendor' => $vendor->only(['id', ...self::FIELDS]), 'types' => $this->master->codes(MasterItem::TYPE_VENDOR_TYPE)]);
    }

    public function update(Request $request, Vendor $vendor): RedirectResponse
    {
        $vendor->update($this->validated($request));

        return redirect()->route('core.vendors.index')->with('success', 'Vendor updated.');
    }

    /** A vendor that already has expenses is only deactivated - its history must stay readable. */
    public function destroy(Vendor $vendor): RedirectResponse
    {
        if ($vendor->expenses()->exists()) {
            $vendor->update(['is_active' => false]);

            return back()->with('success', 'Vendor has expenses, so it was deactivated instead of deleted.');
        }

        $vendor->delete();

        return back()->with('success', 'Vendor deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_VENDOR_TYPE))],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'tin' => ['nullable', 'string', 'max:30'],
            'bin' => ['nullable', 'string', 'max:30'],
            'trade_license' => ['nullable', 'string', 'max:50'],
            'nid' => ['nullable', 'string', 'max:30'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
