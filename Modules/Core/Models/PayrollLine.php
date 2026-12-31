<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollLine extends Model
{
    protected $table = 'core_payroll_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'base_salary' => 'decimal:2', 'earned' => 'decimal:2', 'adjustment' => 'decimal:2', 'staff_deduction' => 'decimal:2', 'bonus' => 'decimal:2',
            'advance_deduction' => 'decimal:2', 'other_deduction' => 'decimal:2', 'net' => 'decimal:2', 'paid_amount' => 'decimal:2',
            'service_days' => 'decimal:1', 'present_days' => 'decimal:1', 'absent_days' => 'decimal:1', 'leave_days' => 'decimal:1', 'unmarked_days' => 'decimal:1',
        ];
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
