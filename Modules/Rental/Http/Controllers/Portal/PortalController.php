<?php

namespace Modules\Rental\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Notice;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\ComplaintService;

/** What a tenant sees of their own tenancy. Every query starts from the logged-in tenant. */
class PortalController extends Controller
{
    public function __construct(private readonly ComplaintService $complaints) {}

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return Auth::guard('tenant')->user();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Lease> */
    private function holding(Tenant $t)
    {
        return Lease::query()->where('tenant_id', $t->id)->whereIn('status', Lease::HOLDING)
            ->with(['building:id,name', 'unit:id,unit_no'])->orderBy('id')->get();
    }

    public function home(): Response
    {
        $t = $this->tenant();
        $leases = $this->holding($t);
        $open = Bill::query()->where('tenant_id', $t->id)->whereIn('status', Bill::OPEN)->where('balance', '>', 0);

        $buildingIds = $leases->pluck('building_id')->unique();

        return Inertia::render('Portal/Home', [
            'leases' => $leases->map(fn (Lease $l) => [
                'id' => $l->id, 'lease_no' => $l->lease_no, 'building' => $l->building?->name, 'unit_no' => $l->unit?->unit_no,
                'rent' => (float) $l->rent, 'start_date' => $l->start_date->toDateString(), 'end_date' => $l->end_date->toDateString(),
                'planned_move_out' => $l->planned_move_out?->toDateString(),
            ]),
            'due' => [
                'total' => (float) (clone $open)->sum('balance'),
                'overdue' => (clone $open)->whereDate('due_date', '<', today()->toDateString())->count(),
                'next' => (clone $open)->orderBy('due_date')->first(['id', 'bill_no', 'billing_month', 'due_date', 'balance']),
            ],
            'lastPayment' => Payment::query()->where('tenant_id', $t->id)->where('status', 'received')->latest('date')->latest('id')
                ->first(['id', 'receipt_no', 'date', 'amount', 'method']),
            'notices' => Notice::query()->live()
                ->where(fn ($q) => $q->whereNull('building_id')->orWhereIn('building_id', $buildingIds))
                ->orderByDesc('is_pinned')->orderByDesc('starts_on')->limit(10)->get(['id', 'title', 'body', 'is_pinned', 'starts_on']),
            'openComplaints' => Complaint::query()->where('tenant_id', $t->id)->whereIn('status', Complaint::ACTIVE)->count(),
            'smsOptOut' => (bool) $t->sms_opt_out,
        ]);
    }

    /** The tenant's own choice: stop (or start again) the bill and payment texts. The portal itself keeps showing everything. */
    public function smsPreference(Request $request): RedirectResponse
    {
        $data = $request->validate(['opt_out' => ['required', 'boolean']]);
        $t = $this->tenant();
        $t->update(['sms_opt_out' => (bool) $data['opt_out']]);

        return back()->with('success', $t->sms_opt_out ? 'You will no longer get text messages from us.' : 'Text messages are switched on again.');
    }

    public function bills(Request $request): Response
    {
        $t = $this->tenant();

        return Inertia::render('Portal/Bills', [
            'bills' => Bill::query()->where('tenant_id', $t->id)->where('status', '!=', 'draft')
                ->with(['unit:id,unit_no', 'building:id,name'])
                ->orderByDesc('billing_month')->orderByDesc('id')->paginate(12)
                ->through(fn (Bill $b) => [
                    'id' => $b->id, 'bill_no' => $b->bill_no, 'month' => $b->billing_month, 'due_date' => $b->due_date->toDateString(),
                    'total' => (float) $b->total, 'paid' => (float) $b->paid_amount, 'balance' => (float) $b->balance,
                    'status' => $b->status, 'overdue' => $b->isOverdue(), 'place' => trim($b->building?->name.' '.$b->unit?->unit_no),
                ]),
        ]);
    }

    public function bill(Bill $bill): Response
    {
        $t = $this->tenant();
        abort_unless($bill->tenant_id === $t->id && $bill->status !== 'draft', 404);

        $bill->load(['items', 'unit:id,unit_no', 'building:id,name', 'allocations.payment:id,receipt_no,date,method,status']);

        return Inertia::render('Portal/BillShow', [
            'bill' => [
                'id' => $bill->id, 'bill_no' => $bill->bill_no, 'month' => $bill->billing_month, 'status' => $bill->status,
                'issue_date' => $bill->issue_date?->toDateString(), 'due_date' => $bill->due_date->toDateString(),
                'place' => trim($bill->building?->name.' '.$bill->unit?->unit_no),
                'subtotal' => (float) $bill->subtotal, 'late_fee' => (float) $bill->late_fee, 'discount' => (float) $bill->discount,
                'advance_adjusted' => (float) $bill->advance_adjusted, 'total' => (float) $bill->total,
                'paid' => (float) $bill->paid_amount, 'balance' => (float) $bill->balance, 'previous_due' => (float) $bill->previous_due,
                'items' => $bill->items->map(fn ($i) => ['description' => $i->description, 'amount' => (float) $i->amount]),
                'payments' => $bill->allocations->filter(fn ($a) => $a->payment && $a->payment->status !== 'reversed')->map(fn ($a) => [
                    'receipt_no' => $a->payment->receipt_no, 'date' => $a->payment->date->toDateString(),
                    'method' => $a->payment->method, 'amount' => (float) $a->amount,
                ])->values(),
            ],
        ]);
    }

    public function payments(): Response
    {
        $t = $this->tenant();

        return Inertia::render('Portal/Payments', [
            'payments' => Payment::query()->where('tenant_id', $t->id)->where('status', 'received')
                ->orderByDesc('date')->orderByDesc('id')->paginate(15)
                ->through(fn (Payment $p) => [
                    'id' => $p->id, 'receipt_no' => $p->receipt_no, 'date' => $p->date->toDateString(),
                    'amount' => (float) $p->amount, 'method' => $p->method, 'ref_no' => $p->ref_no,
                ]),
        ]);
    }

    /** A receipt of the tenant's own payment, to print or save. */
    public function payment(Payment $payment): Response
    {
        $t = $this->tenant();
        abort_unless($payment->tenant_id === $t->id && $payment->status === 'received', 404);

        $payment->load(['building:id,name,address', 'allocations.bill:id,bill_no,billing_month']);

        return Inertia::render('Portal/PaymentShow', [
            'payment' => [
                'id' => $payment->id, 'receipt_no' => $payment->receipt_no, 'date' => $payment->date->toDateString(),
                'amount' => (float) $payment->amount, 'method' => $payment->method, 'ref_no' => $payment->ref_no,
                'advance_credit' => (float) $payment->advance_credit,
                'building' => $payment->building?->only(['name', 'address']), 'tenant' => $t->name,
                'allocations' => $payment->allocations->map(fn ($a) => [
                    'bill_no' => $a->bill?->bill_no, 'month' => $a->bill?->billing_month, 'amount' => (float) $a->amount,
                ])->values(),
            ],
        ]);
    }

    public function complaints(): Response
    {
        $t = $this->tenant();

        return Inertia::render('Portal/Complaints', [
            'complaints' => Complaint::query()->where('tenant_id', $t->id)->with(['building:id,name', 'unit:id,unit_no'])
                ->latest('id')->paginate(15)->through(fn (Complaint $c) => [
                    'id' => $c->id, 'ticket_no' => $c->ticket_no, 'title' => $c->title, 'category' => $c->category, 'status' => $c->status,
                    'place' => $c->unit ? trim($c->building?->name.' '.$c->unit->unit_no) : $c->building?->name,
                    'created' => $c->created_at->format('Y-m-d'), 'resolution_note' => $c->status === 'resolved' || $c->status === 'closed' ? $c->resolution_note : null,
                ]),
            'units' => $this->holding($t)->map(fn (Lease $l) => ['id' => $l->unit_id, 'label' => trim($l->building?->name.' '.$l->unit?->unit_no)]),
            'categories' => Complaint::CATEGORIES,
        ]);
    }

    public function storeComplaint(Request $request): RedirectResponse
    {
        $t = $this->tenant();
        $leases = $this->holding($t);

        $data = $request->validate([
            'unit_id' => ['required', Rule::in($leases->pluck('unit_id')->all())],   // only a flat they live in
            'category' => ['required', Rule::in(Complaint::CATEGORIES)],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);
        $lease = $leases->firstWhere('unit_id', (int) $data['unit_id']);

        $this->complaints->create([
            'building_id' => $lease->building_id, 'unit_id' => $lease->unit_id, 'tenant_id' => $t->id,
            'category' => $data['category'], 'title' => $data['title'], 'description' => $data['description'] ?? null,
            'priority' => 'normal', 'source' => 'tenant',
        ], null, $request->file('photo'));

        return redirect()->route('portal.complaints')->with('success', 'Your complaint was received. We will look into it.');
    }
}
