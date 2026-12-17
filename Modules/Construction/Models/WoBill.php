<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\VendorBill;

/** A Core supplier bill that belongs to a work order (advance, running bill or retention release). */
class WoBill extends Model
{
    protected $table = 'cons_wo_bills';

    protected $guarded = ['id'];

    public function vendorBill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }
}