<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\Labour;
use Modules\Construction\Models\LabourAttendance;
use Modules\Construction\Models\LabourPayment;
use Modules\Construction\Models\LabourPaymentLine;
use Modules\Construction\Models\Project;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\NumberSeries;

/**
 * Site labour: register of people, daily attendance, and a wage sheet that becomes a construction expense when paid.
 *
 *   present = 1 day, half = 0.5 day, overtime = hours x (daily rate / 8)
 *   A draft sheet is "committed" money; paying it books the expense (actual).
 */
class LabourService
{
    public function __construct(private readonly NumberSeries $numbers, private readonly ExpenseService $expenses) {}

    // ───────────────────────── register ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function saveWorker(Project $project, array $data, User $user, ?Labour $labour = null): Labour
    {
        if (! $project->isOpen() && ! $labour) {
            throw ValidationException::withMessages(['project' => 'This project is not running.']);
        }
        $skill = $data['skill'] ?? 'helper';
        if (! in_array($skill, Labour::SKILLS, true)) {
            throw ValidationException::withMessages(['skill' => 'Choose a skill.']);
        }
        $fields = [
            'name' => trim((string) $data['name']),
            'phone' => $data['phone'] ?? null,
            'skill' => $skill,
            'team' => $data['team'] ?? null,
            'daily_rate' => round((float) ($data['daily_rate'] ?? 0), 2),
            'joined_on' => $data['joined_on'] ?? null,
            'left_on' => $data['left_on'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'notes' => $data['notes'] ?? null,
        ];
        if ($fields['name'] === '') {
            throw ValidationException::withMessages(['name' => 'Write the name.']);
        }
        if ($fields['daily_rate'] < 0) {
            throw ValidationException::withMessages(['daily_rate' => 'The rate cannot be negative.']);
        }

        if ($labour) {
            abort_unless($labour->project_id === $project->id, 404);
            $labour->update($fields);

            return $labour->refresh();
        }

        return Labour::create($fields + ['project_id' => $project->id, 'created_by' => $user->id]);
    }

    // ───────────────────────── attendance ─────────────────────────

    /**
     * Mark or change attendance for one day. Empty rows clear a mark.
     *
     * @param  list<array{labour_id: int, status?: string, overtime_hours?: float|int|string, note?: ?string}>  $rows
     * @return int how many people were marked
     */
    public function markDay(Project $project, string $date, array $rows, User $user): int
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'This project is not running.']);
        }
        $day = Carbon::parse($date)->toDateString();
        if (Carbon::parse($day)->gt(today())) {
            throw ValidationException::withMessages(['date' => 'Attendance cannot be marked for a future day.']);
        }

        return DB::transaction(function () use ($project, $day, $rows, $user) {
            $ids = Labour::query()->where('project_id', $project->id)->pluck('id')->all();
            $n = 0;
            foreach (array_values($rows) as $i => $row) {
                $id = (int) ($row['labour_id'] ?? 0);
                if (! in_array($id, $ids, true)) {
                    throw ValidationException::withMessages(["rows.$i.labour_id" => 'Choose a worker of this project.']);
                }
                $status = $row['status'] ?? '';
                if ($status === '' || $status === null) {
                    LabourAttendance::query()->where('labour_id', $id)->whereDate('date', $day)->delete();

                    continue;
                }
                if (! in_array($status, LabourAttendance::STATUSES, true)) {
                    throw ValidationException::withMessages(["rows.$i.status" => 'Choose present, half, absent or holiday.']);
                }
                $ot = round(max(0, (float) ($row['overtime_hours'] ?? 0)), 2);
                if ($ot > 12) {
                    throw ValidationException::withMessages(["rows.$i.overtime_hours" => 'Overtime cannot be more than 12 hours.']);
                }
                LabourAttendance::query()->updateOrCreate(
                    ['labour_id' => $id, 'date' => $day],
                    ['project_id' => $project->id, 'status' => $status, 'overtime_hours' => $ot, 'note' => $row['note'] ?? null, 'marked_by' => $user->id],
                );
                $n++;
            }

            return $n;
        });
    }

    /** Attendance of one day, keyed by labour_id. @return array<int, array{status: string, overtime_hours: float, note: ?string}> */
    public function dayMap(Project $project, string $date): array
    {
        return LabourAttendance::query()->where('project_id', $project->id)->whereDate('date', $date)->get()
            ->mapWithKeys(fn (LabourAttendance $a) => [$a->labour_id => [
                'status' => $a->status, 'overtime_hours' => (float) $a->overtime_hours, 'note' => $a->note,
            ]])->all();
    }

    /**
     * How much each worker earned in a period (not yet on a paid / draft sheet that overlaps).
     *
     * @return list<array{labour: Labour, days_present: float, days_half: float, overtime_hours: float, amount: float}>
     */
    public function earnings(Project $project, string $from, string $to): array
    {
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();
        if ($to < $from) {
            throw ValidationException::withMessages(['period_to' => 'The end is before the start.']);
        }

        $rows = LabourAttendance::query()->where('project_id', $project->id)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with('labour')->get()->groupBy('labour_id');

        $out = [];
        foreach ($rows as $group) {
            /** @var Labour|null $labour */
            $labour = $group->first()->labour;
            if (! $labour) {
                continue;
            }
            $present = $group->where('status', 'present')->count();
            $half = $group->where('status', 'half')->count();
            $ot = round((float) $group->sum('overtime_hours'), 2);
            $amount = $this->wage((float) $labour->daily_rate, $present, $half, $ot);
            if ($amount <= 0 && $present + $half + $ot <= 0) {
                continue;
            }
            $out[] = ['labour' => $labour, 'days_present' => (float) $present, 'days_half' => (float) $half, 'overtime_hours' => $ot, 'amount' => $amount];
        }
        usort($out, fn ($a, $b) => [$a['labour']->team, $a['labour']->skill, $a['labour']->name] <=> [$b['labour']->team, $b['labour']->skill, $b['labour']->name]);

        return $out;
    }

    public function wage(float $rate, float $present, float $half, float $overtimeHours): float
    {
        return round(($present + $half * 0.5) * $rate + $overtimeHours * ($rate / 8), 2);
    }

    // ───────────────────────── wage sheet ─────────────────────────

    public function createPayment(Project $project, string $from, string $to, User $user, ?string $notes = null): LabourPayment
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'This project is not running.']);
        }
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();
        if ($to < $from) {
            throw ValidationException::withMessages(['period_to' => 'The end is before the start.']);
        }
        if (LabourPayment::query()->where('project_id', $project->id)->whereIn('status', ['draft', 'paid'])
            ->whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from)->exists()) {
            throw ValidationException::withMessages(['period_from' => 'A wage sheet already covers part of this period.']);
        }

        $lines = $this->earnings($project, $from, $to);
        if ($lines === []) {
            throw ValidationException::withMessages(['period_from' => 'Nobody worked in this period.']);
        }

        return DB::transaction(function () use ($project, $from, $to, $user, $notes, $lines) {
            $total = round(array_sum(array_column($lines, 'amount')), 2);
            $pay = LabourPayment::create([
                'pay_no' => $this->numbers->next('labour_pay', now()), 'project_id' => $project->id,
                'period_from' => $from, 'period_to' => $to, 'status' => 'draft', 'total' => $total,
                'notes' => $notes, 'created_by' => $user->id,
            ]);
            foreach ($lines as $row) {
                LabourPaymentLine::create([
                    'payment_id' => $pay->id, 'labour_id' => $row['labour']->id,
                    'days_present' => $row['days_present'], 'days_half' => $row['days_half'], 'overtime_hours' => $row['overtime_hours'],
                    'daily_rate' => $row['labour']->daily_rate, 'amount' => $row['amount'],
                ]);
            }

            return $pay->refresh();
        });
    }

    /** Pay the sheet: book a construction expense for the labour cost head. */
    public function pay(LabourPayment $payment, array $data, User $user, ?UploadedFile $signature = null, ?UploadedFile $photo = null): LabourPayment
    {
        return DB::transaction(function () use ($payment, $data, $user, $signature, $photo) {
            $payment = LabourPayment::query()->lockForUpdate()->with('project')->findOrFail($payment->id);
            if ($payment->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only a draft sheet can be paid.']);
            }
            if ((float) $payment->total <= 0) {
                throw ValidationException::withMessages(['total' => 'The sheet has no value.']);
            }
            $method = $data['payment_method'] ?? 'cash';
            if (! in_array($method, LabourPayment::METHODS, true)) {
                throw ValidationException::withMessages(['payment_method' => 'Choose how it was paid.']);
            }
            $mapped = match ($method) {
                'mobile' => 'bkash',
                default => $method,
            };

            if ($payment->expense_id) {
                throw ValidationException::withMessages(['status' => 'This sheet already has a payment expense waiting for approval.']);
            }

            $expense = $this->expenses->create([
                'building_id' => $payment->project->building_id,
                'category_id' => $this->labourCategory()->id,
                'date' => $data['paid_on'] ?? today()->toDateString(),
                'amount' => $payment->total,
                'payment_method' => $mapped,
                'description' => "Labour {$payment->pay_no} ({$payment->period_from->toDateString()} – {$payment->period_to->toDateString()})",
                'notes' => $payment->notes,
            ], $user);

            // Mark paid only when the expense is on the books; otherwise keep draft until approve syncs.
            $payment->update([
                'status' => $expense->status === 'approved' ? 'paid' : 'draft',
                'paid_on' => $data['paid_on'] ?? today()->toDateString(),
                'paid_by' => $user->id,
                'payment_method' => $method,
                'expense_id' => $expense->id,
                'signature_path' => $signature?->store('labour', 'local') ?? $payment->signature_path,
                'photo_path' => $photo?->store('labour', 'local') ?? $payment->photo_path,
            ]);

            return $payment->refresh();
        });
    }

    public function cancelPayment(LabourPayment $payment, ?User $by = null): LabourPayment
    {
        return DB::transaction(function () use ($payment, $by) {
            $payment = LabourPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($payment->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'A paid sheet cannot be cancelled.']);
            }
            // A pay() that is still waiting on expense approval must drop that expense too.
            if ($payment->expense_id) {
                $expense = \Modules\Core\Models\Expense::query()->lockForUpdate()->find($payment->expense_id);
                if ($expense && $expense->status === 'pending') {
                    $actor = $by ?? ($payment->paid_by ? User::query()->find($payment->paid_by) : null);
                    if (! $actor) {
                        throw ValidationException::withMessages(['status' => 'Cannot cancel the linked expense without a user.']);
                    }
                    $this->expenses->cancel($expense, 'Labour sheet cancelled before expense approval.', $actor);
                } elseif ($expense && $expense->status === 'approved') {
                    throw ValidationException::withMessages(['status' => 'The linked expense is already approved; reverse it from Expenses first.']);
                }
            }
            $payment->update([
                'status' => 'cancelled',
                'expense_id' => null,
                'paid_on' => null,
                'paid_by' => null,
                'payment_method' => null,
            ]);

            return $payment->refresh();
        });
    }

    /** Draft wage sheets are money promised but not paid. */
    public function committed(Project $project): float
    {
        return round((float) LabourPayment::query()->where('project_id', $project->id)->where('status', 'draft')->sum('total'), 2);
    }

    private function labourCategory(): ExpenseCategory
    {
        $name = config('cpms.construction.cost_heads.labour', 'Labour');

        return ExpenseCategory::query()->firstOrCreate(
            ['name' => $name, 'module' => 'construction'],
            ['type' => 'capital', 'is_active' => true],
        );
    }

    /** @return array{workers: int, present_today: int, owed: float, paid_month: float} */
    public function snapshot(Project $project, ?Carbon $now = null): array
    {
        $now ??= today();
        $present = LabourAttendance::query()->where('project_id', $project->id)->whereDate('date', $now)->whereIn('status', ['present', 'half'])->count();

        return [
            'workers' => Labour::query()->where('project_id', $project->id)->where('is_active', true)->count(),
            'present_today' => $present,
            'owed' => $this->committed($project),
            'paid_month' => round((float) LabourPayment::query()->where('project_id', $project->id)->where('status', 'paid')
                ->whereMonth('paid_on', $now->month)->whereYear('paid_on', $now->year)->sum('total'), 2),
        ];
    }
}
