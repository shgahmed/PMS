<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\MaintenanceLog;
use Modules\Rental\Models\MaintenanceSchedule;

/**
 * Planned servicing of lifts, pumps, generators ... Marking a job done writes a log line,
 * moves the schedule to its next due date and, when it cost money, books the expense in the same step.
 */
class AssetService
{
    /** asset category => expense category name */
    private const EXPENSE_CATEGORY = [
        'lift' => 'Lift',
        'generator' => 'Generator / IPS',
        'pump' => 'Maintenance - Plumbing',
        'tank' => 'Maintenance - Plumbing',
        'ac' => 'Maintenance - Electrical',
        'fire' => 'Security & Safety',
        'cctv' => 'Security & Safety',
        'electrical' => 'Maintenance - Electrical',
        'other' => 'Maintenance - Civil',
    ];

    public function __construct(private readonly ExpenseService $expenses) {}

    /** @param  array{title: string, every: int, unit: string, next_due_on: string, assignee_id?: ?int, est_cost?: mixed, notes?: ?string, is_active?: bool}  $data */
    public function saveSchedule(Asset $asset, array $data, ?MaintenanceSchedule $schedule = null): MaintenanceSchedule
    {
        $values = [
            'title' => $data['title'],
            'every' => (int) $data['every'],
            'unit' => $data['unit'],
            'next_due_on' => Carbon::parse($data['next_due_on'])->toDateString(),
            'assignee_id' => $data['assignee_id'] ?? null,
            'est_cost' => Money::fmt(Money::cents($data['est_cost'] ?? 0)),
            'notes' => $data['notes'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];

        if ($schedule) {
            if ($schedule->asset_id !== $asset->id) {
                throw ValidationException::withMessages(['schedule' => 'This schedule belongs to another asset.']);
            }
            $schedule->update($values);

            return $schedule;
        }

        return $asset->schedules()->create($values);
    }

    /**
     * Record a job done on an asset.
     *
     * @param  array{done_on: string, type?: string, note?: ?string, cost?: mixed, category_id?: ?int, payment_method?: ?string, petty_cash_account_id?: ?int}  $data
     */
    public function perform(Asset $asset, ?MaintenanceSchedule $schedule, array $data, User $by, ?UploadedFile $photo = null): MaintenanceLog
    {
        $doneOn = Carbon::parse($data['done_on'])->startOfDay();
        if ($doneOn->gt(today())) {
            throw ValidationException::withMessages(['done_on' => 'The date cannot be in the future.']);
        }
        if ($schedule && $schedule->asset_id !== $asset->id) {
            throw ValidationException::withMessages(['schedule_id' => 'This schedule belongs to another asset.']);
        }

        $cost = Money::cents($data['cost'] ?? 0);
        if ($cost > 0 && ! $by->can('core.expenses.create')) {
            throw ValidationException::withMessages(['cost' => 'You are not allowed to book an expense. Leave the cost empty.']);
        }
        if ($cost > 0 && empty($data['payment_method'])) {
            throw ValidationException::withMessages(['payment_method' => 'Choose how it was paid.']);
        }

        return DB::transaction(function () use ($asset, $schedule, $data, $by, $photo, $doneOn, $cost) {
            $expenseId = null;
            if ($cost > 0) {
                $expenseId = $this->expenses->create([
                    'building_id' => $asset->building_id,
                    'category_id' => $data['category_id'] ?? $this->expenseCategory($asset)->id,
                    'date' => $doneOn->toDateString(),
                    'amount' => Money::fmt($cost),
                    'payment_method' => $data['payment_method'],
                    'petty_cash_account_id' => $data['petty_cash_account_id'] ?? null,
                    'vendor_id' => $asset->vendor_id,
                    'description' => ($schedule?->title ?? 'Repair')." - {$asset->name}",
                ], $by)->id;
            }

            $log = MaintenanceLog::create([
                'asset_id' => $asset->id,
                'schedule_id' => $schedule?->id,
                'type' => $schedule ? 'preventive' : ($data['type'] ?? 'repair'),
                'done_on' => $doneOn->toDateString(),
                'done_by' => $by->id,
                'note' => $data['note'] ?? null,
                'cost' => Money::fmt($cost),
                'expense_id' => $expenseId,
                'photo_path' => $photo?->store('maintenance', 'local'),
            ]);

            if ($schedule) {
                $schedule = MaintenanceSchedule::lockForUpdate()->findOrFail($schedule->id);

                // an older job entered late must not push the schedule backwards
                if ($schedule->last_done_on === null || $doneOn->gte($schedule->last_done_on)) {
                    $schedule->update(['last_done_on' => $doneOn->toDateString(), 'next_due_on' => $schedule->addInterval($doneOn)->toDateString()]);
                }
            }

            return $log;
        });
    }

    public function expenseCategory(Asset $asset): ExpenseCategory
    {
        $name = self::EXPENSE_CATEGORY[$asset->category] ?? 'Maintenance - Civil';

        return ExpenseCategory::firstOrCreate(['name' => $name, 'module' => 'rental'], ['type' => 'operating']);
    }
}
