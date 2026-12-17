<?php

namespace Modules\Rental\Listeners;

use Modules\Core\Events\ChequeBounced;
use Modules\Rental\Models\Payment;
use Modules\Rental\Services\PaymentService;

/** The tenant's cheque came back: the rent it was meant to pay is unpaid again. */
class ReverseReceiptOnChequeBounce
{
    public function __construct(private readonly PaymentService $payments) {}

    public function handle(ChequeBounced $event): void
    {
        if ($event->cheque->source_type !== 'rental_payment') {
            return;
        }

        $payment = Payment::query()->find($event->cheque->source_id);
        if ($payment && $payment->status === 'received') {
            $this->payments->reverse($payment, 'Cheque bounced'.($event->reason ? ': '.$event->reason : '').' (cheque '.($event->cheque->cheque_no ?? '-').')', $event->by);
        }
    }
}