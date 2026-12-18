<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Database\Factories\ExpenseFactory;

/**
 * status: pending -> approved | rejected ; pending/approved -> cancelled
 * Only "approved" expenses count in reports and petty cash.
 */
class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use Auditable, HasFactory;

    protected static function newFactory(): ExpenseFactory
    {
        return ExpenseFactory::new();
    }

    public const METHODS = ['cash', 'bkash', 'nagad', 'bank', 'cheque', 'petty_cash'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected $table = 'core_expenses';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'approved_at' => 'datetime', 'amount' => 'decimal:2'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function vendorBill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    public function pettyCashAccount(): BelongsTo
    {
        return $this->belongsTo(PettyCashAccount::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
