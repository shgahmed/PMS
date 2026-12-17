<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\VendorLedgerService;

class VendorLedgerController
{
    public function __construct(private readonly VendorLedgerService $ledger) {}

    public function show(Request $request, Vendor $vendor): Response
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        return Inertia::render('Core/Vendors/Ledger', [
            'vendor' => $vendor->only(['id', 'name', 'phone', 'contact_person', 'type', 'is_active']),
            'filters' => ['from' => $data['from'] ?? '', 'to' => $data['to'] ?? ''],
            'ledger' => $this->ledger->build($vendor, $request->user(), $data['from'] ?? null, $data['to'] ?? null),
            'canPay' => $request->user()->can('core.expenses.create'),
        ]);
    }
}
