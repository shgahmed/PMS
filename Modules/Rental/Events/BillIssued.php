<?php

namespace Modules\Rental\Events;

use Modules\Rental\Models\Bill;

/** A bill got its number and was handed to the tenant. */
class BillIssued
{
    public function __construct(public readonly Bill $bill) {}
}
