<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\PaymentService;
use Modules\Rental\Support\CustomerAccess;
use Modules\Rental\Support\Money;

/** A tenant login pays its own open bills, on the "Make payment" form or through the same checkout the portal uses. */
class CustomerPayController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    /** "Make payment": the staff receive-payment form, limited to the customer's own bills. */
    public function create(Request $request): InertiaResponse
    {
        abort_unless(CustomerAccess::canMakePayment($request->user()), 403);
        $tenant = Tenant::query()->find(CustomerAccess::tenantId($request->user()));

        $buildings = collect();
        $openBills = collect();
        $buildingId = $billId = $notice = null;

        if ($tenant) {
            $own = Lease::where('tenant_id', $tenant->id)->pluck('building_id')
                ->merge(Bill::where('tenant_id', $tenant->id)->whereIn('status', Bill::OPEN)->pluck('building_id'))->unique();
            $buildings = Building::query()->visibleTo($request->user())->whereIn('core_buildings.id', $own)
                ->orderBy('name')->get(['core_buildings.id', 'name']);
            $ids = $buildings->pluck('id')->map(fn ($id) => (int) $id);

            $buildingId = $request->integer('building_id') ?: null;
            abort_if($buildingId && ! $ids->contains($buildingId), 403);

            if ($requested = $request->integer('bill_id')) {
                $bill = Bill::query()->where('tenant_id', $tenant->id)->whereKey($requested)->first();
                $payable = $bill && in_array($bill->status, Bill::OPEN, true) && Money::cents($bill->balance) > 0;
                if ($bill && $ids->contains((int) $bill->building_id)) {
                    $buildingId = (int) $bill->building_id;
                }
                if ($payable && $ids->contains((int) $bill->building_id)) {
                    $billId = $bill->id;
                } else {
                    $notice = [
                        'status' => match (true) {
                            ! $bill => 'missing',
                            in_array($bill->status, ['paid', 'cancelled', 'draft'], true) => $bill->status,
                            default => 'missing',
                        },
                        'bill' => $bill?->bill_no ?? '#'.$requested,
                        'pdf_id' => $bill && $bill->status !== 'cancelled' && $ids->contains((int) $bill->building_id) ? $bill->id : null,
                    ];
                }
            }

            // Start in the building where something is owed.
            $buildingId ??= (int) ($this->openBills($tenant)->whereIn('building_id', $ids)->orderBy('due_date')->value('building_id') ?: $ids->first()) ?: null;

            if ($buildingId) {
                $openBills = $this->openBills($tenant)->where('building_id', $buildingId)
                    ->with('unit:id,unit_no')->orderBy('due_date')->orderBy('id')->get()
                    ->map(fn (Bill $b) => [
                        'id' => $b->id, 'bill_no' => $b->bill_no, 'billing_month' => $b->billing_month, 'bill_kind' => $b->bill_kind, 'unit_no' => $b->unit?->unit_no,
                        'due_date' => $b->due_date->toDateString(), 'balance' => $b->balance, 'overdue' => $b->isOverdue(),
                    ]);
            }
        }

        return Inertia::render('Rental/Payments/Create', [
            'customer' => true,
            'notice' => $notice,
            'buildings' => $buildings,
            'tenants' => $tenant ? [$tenant->only(['id', 'name', 'phone'])] : [],
            'openBills' => $openBills,
            'selected' => ['building_id' => $buildingId, 'tenant_id' => $buildingId ? $tenant->id : null, 'bill_id' => $billId],
            'methods' => $this->methods(),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(CustomerAccess::canMakePayment($request->user()), 403);
        $tenant = Tenant::query()->find(CustomerAccess::tenantId($request->user()));
        abort_unless($tenant, 403);

        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'bill_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', Rule::in($this->methods())],
            'ref_no' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $buildingId = (int) $data['building_id'];
        abort_unless(Building::query()->visibleTo($request->user())->whereKey($buildingId)->exists(), 403);

        $payment = DB::transaction(function () use ($request, $tenant, $buildingId, $data) {
            $open = $this->openBills($tenant)->where('building_id', $buildingId)->lockForUpdate()->get();

            if ($open->isEmpty()) {
                throw ValidationException::withMessages(['amount' => 'You have no open bills to pay in this building.']);
            }
            if (! empty($data['bill_id']) && ! $open->contains('id', (int) $data['bill_id'])) {
                throw ValidationException::withMessages(['bill_id' => 'The selected bill is no longer open. Reload the page and choose again.']);
            }
            // Checked again inside submit, counting payments already waiting for approval.
            return $this->payments->submit($tenant, $buildingId, $data, $request->user());
        });

        $this->notifyStaff($payment);

        return ($request->user()->can('rental.payments.view')
            ? redirect()->route('rental.payments.show', $payment)
            : redirect('/dashboard'))->with('success', 'Payment submitted. It will show as paid after the office approves it.');
    }

    /** Tell staff who can receive payments in this building that a customer payment is waiting. */
    private function notifyStaff(Payment $payment): void
    {
        $payment->loadMissing('tenant');
        \App\Models\User::query()->where('is_active', true)
            ->where(fn ($q) => $q->permission('rental.payments.receive')->orWhereHas('roles', fn ($r) => $r->where('name', config('cpms.owner_role', 'owner'))))
            ->get()
            ->filter(fn (\App\Models\User $u) => ! CustomerAccess::only($u) && $u->can('rental.payments.receive')
                && Building::query()->visibleTo($u)->whereKey($payment->building_id)->exists())
            ->each(fn (\App\Models\User $u) => $u->notify(new \Modules\Core\Notifications\Alert(
                'payment_pending',
                'warn',
                ['tenant' => $payment->tenant?->name ?? '', 'amount' => number_format((float) $payment->amount, 2), 'request' => $payment->receipt_no],
                '/rental/payments/'.$payment->id,
                'payment_pending:'.$payment->id,
                $payment->building_id,
            )));
    }

    private function openBills(Tenant $tenant): Builder
    {
        return Bill::query()->where('tenant_id', $tenant->id)->whereIn('status', Bill::OPEN)->where('balance', '>', 0);
    }

    /** @return list<string> */
    private function methods(): array
    {
        // A cheque has to be taken in by a staff user.
        return array_values(array_diff(app(MasterDataService::class)->codes(MasterItem::TYPE_RENT_PAYMENT_METHOD), ['cheque']));
    }

    public function pay(Request $request, Bill $bill): Response
    {
        $tenant = $this->tenant($request, $bill);
        abort_unless($this->enabled(), 404);
        abort_unless((float) $bill->balance > 0 && in_array($bill->status, Bill::OPEN, true), 422, 'This bill has nothing to pay.');

        $base = rtrim((string) config('cpms.portal.payment_url'), '');
        $amount = number_format((float) $bill->balance, 2, '.', '');
        $returnUrl = URL::temporarySignedRoute('rental.bills.pay.return', now()->addHours(2), ['bill' => $bill->id, 'amount' => $amount]);
        $query = http_build_query([
            'bill_id' => $bill->id,
            'bill_no' => $bill->bill_no,
            'amount' => $amount,
            'currency' => 'BDT',
            'tenant' => $tenant->name,
            'phone' => $tenant->phone,
            'return_url' => $returnUrl,
            'cancel_url' => route('rental.bills.show', $bill),
        ]);

        return Inertia::location($base.(str_contains($base, '?') ? '&' : '?').$query);
    }

    public function payReturn(Request $request): RedirectResponse
    {
        abort_unless($request->hasValidSignature(), 403);
        $bill = Bill::query()->findOrFail($request->integer('bill'));
        $tenant = $this->tenant($request, $bill);

        if (! config('cpms.portal.payment_auto_settle', true)) {
            return redirect()->route('rental.bills.show', $bill)
                ->with('success', 'Returned from the payment page. If you paid, it will show after the payment is confirmed.');
        }

        $ref = 'PORTAL-'.$bill->bill_no;
        $expected = number_format((float) $request->query('amount'), 2, '.', '');

        $payment = DB::transaction(function () use ($tenant, $bill, $ref, $expected) {
            $locked = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            $existing = Payment::query()->where('tenant_id', $tenant->id)->where('ref_no', $ref)->where('status', 'received')->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            if ((float) $locked->balance <= 0 || ! in_array($locked->status, Bill::OPEN, true)) {
                return null;
            }
            $due = number_format((float) $locked->balance, 2, '.', '');
            abort_unless($expected === $due, 422, 'Payment amount no longer matches the bill balance.');

            return $this->payments->receive($tenant, (int) $locked->building_id, [
                'amount' => $due,
                'date' => today()->toDateString(),
                'method' => 'online',
                'ref_no' => $ref,
                'note' => 'Online customer payment (demo/sandbox settle)',
                'bill_id' => $locked->id,
            ], null);
        });

        if (! $payment) {
            return redirect()->route('rental.bills.show', $bill)->with('success', 'This bill is already settled.');
        }

        return redirect()->route('rental.payments.show', $payment)->with('success', 'Payment received. Thank you.');
    }

    private function tenant(Request $request, Bill $bill): Tenant
    {
        abort_unless(CustomerAccess::only($request->user()) && CustomerAccess::owns($request->user(), $bill->tenant_id), 403);
        abort_if($bill->status === 'draft', 404);

        return Tenant::query()->findOrFail($bill->tenant_id);
    }

    private function enabled(): bool
    {
        return (bool) config('cpms.portal.payment_enabled', true) && filled(config('cpms.portal.payment_url'));
    }
}
