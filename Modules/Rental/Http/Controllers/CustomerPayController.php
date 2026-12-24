<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\PaymentService;
use Modules\Rental\Support\CustomerAccess;

/** A tenant login pays its own open bill through the same checkout the portal uses. */
class CustomerPayController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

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
