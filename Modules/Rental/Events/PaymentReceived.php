<?php

namespace Modules\Rental\Events;

use Modules\Rental\Models\Payment;

/** Money was received from a tenant (not fired for deposit adjustments). */
class PaymentReceived
{
    public function __construct(public readonly Payment $payment) {}
}
