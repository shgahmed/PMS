<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Payroll;
use Modules\Core\Models\PayrollLine;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAdvance;
use Modules\Core\Models\StaffAttendance;
use Modules\Core\Support\Money;

/**
 * Monthly salary sheets, advances and payment.
 *
 *  - A sheet is built from the attendance of the month (draft), edited, then finalised (locked) and paid line by line.
 *  - Monthly pay: salary x (days employed - absent days) / days in month. A day nobody marked counts as worked.
 *    Daily pay: rate x days worked; only days marked present count.
 *  - Advances are paid out as an expense right away and taken back from the next salaries (oldest first).
 *    What is still owed is derived from the finalised sheets, so re-opening a sheet restores the balance by itself.
 *  - Every payment becomes a "Staff & Salary" expense, so building reports include salaries automatically.
 */
class PayrollService
{
    public function __construct(private readonly ExpenseService $expenses) {}

    // ---- sheets -----------------------------------------------------------------------------

    public function generate(string $month, ?int $buildingId, User $user): Payroll
    {
        $monthStart = $this->monthStart($month);
        if ($monthStart->gt(today())) {
            throw ValidationException::withMessages(['month' => 'You cannot make a salary sheet for a future month.']);
        }
        $this->authorizeScope($buildingId, $user);

        return DB::transaction(function () use ($month, $buildingId, $user) {
            $scope = $buildingId ? (string) $buildingId : 'ho';

            if (Payroll::where('month', $month)->where('scope', $scope)->exists()) {
                throw ValidationException::withMessages(['month' => 'A salary sheet for this month and building already exists.']);
            }

            $staff = $this->eligible($month, $buildingId);
            if ($staff->isEmpty()) {
                throw ValidationException::withMessages(['building_id' => 'No staff were employed here in this month.']);
            }

            $payroll = Payroll::create(['month' => $month, 'building_id' => $buildingId, 'scope' => $scope, 'created_by' => $user->id]);

            foreach ($staff as $member) {
                $line = new PayrollLine(['payroll_id' => $payroll->id, 'staff_id' => $member->id]);
                $this->compute($line, $member, $month, keep: false);
                $line->save();
            }

            return $payroll;
        });
    }

    /** Re-read attendance and advances. Bonus, other deduction and notes typed in by hand are kept. */
    public function recalculate(Payroll $payroll): Payroll
    {
        return DB::transaction(function () use ($payroll) {
            $payroll = $this->draft($payroll);
            $eligible = $this->eligible($payroll->month, $payroll->building_id)->keyBy('id');

            foreach ($payroll->lines()->get() as $line) {
                $member = $eligible->pull($line->staff_id);
                if (! $member) {
                    $line->delete();   // left or removed in the meantime

                    continue;
                }
                $this->compute($line, $member, $payroll->month, keep: true);
                $line->save();
            }

            foreach ($eligible as $member) {   // joined after the sheet was made
                $line = new PayrollLine(['payroll_id' => $payroll->id, 'staff_id' => $member->id]);
                $this->compute($line, $member, $payroll->month, keep: false);
                $line->save();
            }

            return $payroll;
        });
    }

    /** @param  array{bonus?: mixed, other_deduction?: mixed, advance_deduction?: mixed, note?: ?string}  $data */
    public function updateLine(PayrollLine $line, array $data): PayrollLine
    {
        return DB::transaction(function () use ($line, $data) {
            $line = PayrollLine::lockForUpdate()->findOrFail($line->id);
            $this->draft($line->payroll);

            $line->bonus = Money::fmt(Money::cents($data['bonus'] ?? $line->bonus));
            $line->other_deduction = Money::fmt(Money::cents($data['other_deduction'] ?? $line->other_deduction));
            $line->note = $data['note'] ?? $line->note;

            if (array_key_exists('advance_deduction', $data) && $data['advance_deduction'] !== null) {
                $wanted = Money::cents($data['advance_deduction']);
                if ($wanted > $this->advanceOutstanding($line->staff_id)['outstanding_cents']) {
                    throw ValidationException::withMessages(['advance_deduction' => 'More than the staff member still owes.']);
                }
                $line->advance_deduction = Money::fmt($wanted);
            }

            $this->settle($line);
            $line->save();

            return $line;
        });
    }

    /** Eid-style bonus for the whole sheet: a percentage of one month's salary (daily staff: of what they earned). */
    public function bonusAll(Payroll $payroll, float $percent): Payroll
    {
        return DB::transaction(function () use ($payroll, $percent) {
            $payroll = $this->draft($payroll);

            foreach ($payroll->lines()->get() as $line) {
                $basis = $line->salary_type === 'daily' ? Money::cents($line->earned) : Money::cents($line->base_salary);
                $line->bonus = Money::fmt((int) round($basis * $percent / 100));
                $this->settle($line);
                $line->save();
            }

            return $payroll;
        });
    }

    public function finalize(Payroll $payroll, User $by): Payroll
    {
        return DB::transaction(function () use ($payroll, $by) {
            $payroll = $this->draft($payroll);

            if (! $payroll->lines()->exists()) {
                throw ValidationException::withMessages(['status' => 'The sheet has no lines.']);
            }
            if ($payroll->lines()->where('net', '<', 0)->exists()) {
                throw ValidationException::withMessages(['status' => 'A line has a negative net amount. Reduce its deductions first.']);
            }

            $payroll->update(['status' => 'final', 'finalized_at' => now(), 'finalized_by' => $by->id]);

            return $payroll;
        });
    }

    /** Back to draft - only while nobody has been paid. */
    public function reopen(Payroll $payroll): Payroll
    {
        return DB::transaction(function () use ($payroll) {
            $payroll = Payroll::lockForUpdate()->findOrFail($payroll->id);

            if ($payroll->status !== 'final' || $payroll->lines()->where('paid_amount', '>', 0)->exists()) {
                throw ValidationException::withMessages(['status' => 'Only a finalised sheet without payments can be re-opened.']);
            }

            $payroll->update(['status' => 'draft', 'finalized_at' => null, 'finalized_by' => null]);

            return $payroll;
        });
    }

    /** Draft sheets can be thrown away. */
    public function delete(Payroll $payroll): void
    {
        DB::transaction(function () use ($payroll) {
            $this->draft($payroll)->delete();
        });
    }

    /** @param  array{method: string, date: string}  $data */
    public function pay(PayrollLine $line, array $data, User $by): PayrollLine
    {
        return DB::transaction(function () use ($line, $data, $by) {
            $line = PayrollLine::lockForUpdate()->findOrFail($line->id);
            $payroll = Payroll::lockForUpdate()->findOrFail($line->payroll_id);

            if ($payroll->status === 'draft') {
                throw ValidationException::withMessages(['status' => 'Finalise the sheet before paying.']);
            }
            if (Money::cents($line->paid_amount) > 0) {
                throw ValidationException::withMessages(['status' => 'This line is already paid.']);
            }
            if (Money::cents($line->net) <= 0) {
                throw ValidationException::withMessages(['status' => 'There is nothing to pay on this line.']);
            }
            if (! in_array($data['method'], array_diff(Expense::METHODS, ['petty_cash']), true)) {
                throw ValidationException::withMessages(['method' => 'Choose how the salary is paid.']);
            }

            $staff = Staff::withTrashed()->findOrFail($line->staff_id);

            if ($line->expense_id) {
                throw ValidationException::withMessages(['status' => 'This line already has a payment expense waiting for approval.']);
            }

            $expense = $this->expenses->create([
                'building_id' => $payroll->building_id,
                'category_id' => $this->category()->id,
                'date' => $data['date'],
                'description' => "Salary {$payroll->month} - {$staff->name} ({$staff->code})",
                'amount' => $line->net,
                'payment_method' => $data['method'],
            ], $by);

            // Mark paid only when the expense is on the books; ExpenseService::approve syncs pending lines.
            $paid = $expense->status === 'approved';
            $line->update([
                'paid_amount' => $paid ? $line->net : 0,
                'paid_on' => $paid ? $data['date'] : null,
                'paid_method' => $data['method'],
                'expense_id' => $expense->id,
            ]);

            if ($paid) {
                $unpaid = $payroll->lines()->where('net', '>', 0)->where('paid_amount', '<=', 0)->exists();
                if (! $unpaid) {
                    $payroll->update(['status' => 'paid']);
                }
            }

            return $line;
        });
    }

    // ---- advances ---------------------------------------------------------------------------

    /** @param  array{date: string, amount: mixed, installment?: mixed, reason?: ?string, method: string}  $data */
    public function giveAdvance(Staff $staff, array $data, User $by): StaffAdvance
    {
        $amount = Money::cents($data['amount']);
        $installment = Money::cents($data['installment'] ?? 0);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount given.']);
        }
        if ($installment > $amount) {
            throw ValidationException::withMessages(['installment' => 'The monthly deduction cannot be more than the advance.']);
        }
        if (! $staff->is_active || $staff->left_on) {
            throw ValidationException::withMessages(['staff_id' => 'This person has left.']);
        }
        if (! in_array($data['method'], array_diff(Expense::METHODS, ['petty_cash']), true)) {
            throw ValidationException::withMessages(['method' => 'Choose how the money was paid.']);
        }

        return DB::transaction(function () use ($staff, $data, $by, $amount, $installment) {
            $expense = $this->expenses->create([
                'building_id' => $staff->building_id,
                'category_id' => $this->category()->id,
                'date' => $data['date'],
                'description' => "Salary advance - {$staff->name} ({$staff->code})",
                'amount' => Money::fmt($amount),
                'payment_method' => $data['method'],
            ], $by);

            return StaffAdvance::create([
                'staff_id' => $staff->id,
                'date' => $data['date'],
                'amount' => Money::fmt($amount),
                'installment' => Money::fmt($installment),
                'reason' => $data['reason'] ?? null,
                'expense_id' => $expense->id,
                'created_by' => $by->id,
            ]);
        });
    }

    /** A wrong entry can be cancelled while nothing has been taken back yet; the expense is cancelled with it. */
    public function cancelAdvance(StaffAdvance $advance, User $by): StaffAdvance
    {
        return DB::transaction(function () use ($advance, $by) {
            $advance = StaffAdvance::lockForUpdate()->findOrFail($advance->id);

            if ($advance->status !== 'active') {
                throw ValidationException::withMessages(['status' => 'This advance is already cancelled.']);
            }

            $row = collect($this->advanceOutstanding($advance->staff_id)['advances'])->firstWhere('id', $advance->id);
            if ($row && $row['recovered_cents'] > 0) {
                throw ValidationException::withMessages(['status' => 'Part of this advance was already deducted from a salary.']);
            }

            $advance->update(['status' => 'cancelled']);

            $expense = $advance->expense;
            if ($expense && in_array($expense->status, ['pending', 'approved'], true)) {
                $this->expenses->cancel($expense, 'Advance cancelled', $by);
            }

            return $advance;
        });
    }

    /**
     * What a staff member still owes, oldest advance first.
     *
     * @return array{outstanding_cents: int, next_cents: int, advances: list<array<string, mixed>>}
     */
    public function advanceOutstanding(int $staffId): array
    {
        $taken = PayrollLine::query()->where('staff_id', $staffId)
            ->whereHas('payroll', fn ($q) => $q->whereIn('status', ['final', 'paid']))
            ->get(['advance_deduction'])->sum(fn ($l) => Money::cents($l->advance_deduction));

        $rows = [];
        $outstanding = 0;
        $next = 0;

        foreach (StaffAdvance::where('staff_id', $staffId)->where('status', 'active')->orderBy('date')->orderBy('id')->get() as $a) {
            $amount = Money::cents($a->amount);
            $recovered = min($taken, $amount);
            $taken -= $recovered;
            $left = $amount - $recovered;
            $installment = Money::cents($a->installment);

            $rows[] = [
                'id' => $a->id,
                'date' => $a->date->toDateString(),
                'amount_cents' => $amount,
                'recovered_cents' => $recovered,
                'left_cents' => $left,
                'installment_cents' => $installment,
                'reason' => $a->reason,
            ];
            $outstanding += $left;
            $next += $left > 0 ? ($installment > 0 ? min($installment, $left) : $left) : 0;
        }

        return ['outstanding_cents' => $outstanding, 'next_cents' => $next, 'advances' => $rows];
    }

    // ---- calculation ------------------------------------------------------------------------

    /**
     * Fills a line from attendance and advances.
     *
     * @param  bool  $keep  keep the manual bonus / other deduction / note already on the line
     */
    private function compute(PayrollLine $line, Staff $staff, string $month, bool $keep): void
    {
        $first = $this->monthStart($month);
        $last = $first->copy()->endOfMonth()->startOfDay();
        $daysInMonth = $first->daysInMonth;

        $from = $staff->joined_on->copy()->startOfDay()->max($first);
        $to = ($staff->left_on ? $staff->left_on->copy()->startOfDay() : $last)->min($last);
        $service = max(0, (int) $from->diffInDays($to) + 1);

        $counts = StaffAttendance::query()->where('staff_id', $staff->id)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        $n = fn (string $s) => (int) ($counts[$s] ?? 0);
        $present = $n('present') + $n('late') + $n('half_day') * 0.5;
        $absent = $n('absent') + $n('half_day') * 0.5;
        $leave = $n('leave') + $n('holiday');
        $marked = $counts->sum();
        $unmarked = max(0, $service - $marked);

        $base = Money::cents($staff->base_salary);
        $earned = $staff->salary_type === 'daily'
            ? (int) round($base * $present)
            : (int) max(0, round($base * ($service - $absent) / $daysInMonth));

        $line->fill([
            'salary_type' => $staff->salary_type,
            'base_salary' => Money::fmt($base),
            'days_in_month' => $daysInMonth,
            'service_days' => $service,
            'present_days' => $present,
            'absent_days' => $absent,
            'leave_days' => $leave,
            'unmarked_days' => $unmarked,
            'earned' => Money::fmt($earned),
            'adjustment' => Money::fmt(Money::cents($staff->pay_adjustment ?? 0)),
            'staff_deduction' => Money::fmt(Money::cents($staff->pay_deduction ?? 0)),
            'bonus' => $keep ? $line->bonus : '0.00',
            'other_deduction' => $keep ? $line->other_deduction : '0.00',
            'note' => $keep ? $line->note : null,
        ]);

        $line->advance_deduction = Money::fmt($this->advanceOutstanding($staff->id)['next_cents']);
        $this->settle($line);
    }

    /** Net = earned + adjustment + bonus - deductions; the advance deduction never takes more than the person would receive. */
    private function settle(PayrollLine $line): void
    {
        $gross = Money::cents($line->earned) + Money::cents($line->adjustment ?? 0) + Money::cents($line->bonus);
        $other = Money::cents($line->other_deduction) + Money::cents($line->staff_deduction ?? 0);
        $advance = min(Money::cents($line->advance_deduction), max(0, $gross - $other));

        $line->advance_deduction = Money::fmt($advance);
        $line->net = Money::fmt($gross - $other - $advance);
    }

    /** @return \Illuminate\Support\Collection<int, Staff> */
    private function eligible(string $month, ?int $buildingId)
    {
        $first = $this->monthStart($month);
        $last = $first->copy()->endOfMonth();

        return Staff::query()
            ->when($buildingId, fn ($q) => $q->where('building_id', $buildingId), fn ($q) => $q->whereNull('building_id'))
            ->whereDate('joined_on', '<=', $last->toDateString())
            ->where(fn ($w) => $w->where(fn ($a) => $a->whereNull('left_on')->where('is_active', true))
                ->orWhereDate('left_on', '>=', $first->toDateString()))
            ->orderBy('name')->get();
    }

    private function draft(Payroll $payroll): Payroll
    {
        $payroll = Payroll::lockForUpdate()->findOrFail($payroll->id);

        if ($payroll->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'This salary sheet is locked.']);
        }

        return $payroll;
    }

    private function authorizeScope(?int $buildingId, User $user): void
    {
        $ok = $buildingId
            ? Building::query()->visibleTo($user)->whereKey($buildingId)->exists()
            : Building::seesAll($user);

        if (! $ok) {
            throw ValidationException::withMessages(['building_id' => 'You cannot make a salary sheet for this building.']);
        }
    }

    private function monthStart(string $month): Carbon
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Choose a valid month.']);
        }

        return Carbon::createFromFormat('!Y-m', $month);
    }

    private function category(): ExpenseCategory
    {
        return ExpenseCategory::firstOrCreate(
            ['name' => 'Staff & Salary', 'module' => 'rental'],
            ['name_bn' => 'স্টাফ ও বেতন', 'type' => 'operating'],
        );
    }
}
