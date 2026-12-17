<?php

namespace Modules\Core\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAttendance;

/**
 * "I am here": a person marks their own attendance from the phone, with a selfie and (when the phone gives it) the place.
 * A day the manager already settled as absent / leave / holiday is not overwritten.
 */
class SelfAttendanceService
{
    /** @param  array{lat?: ?float, lng?: ?float}  $where */
    public function checkIn(Staff $staff, ?UploadedFile $photo, array $where = []): StaffAttendance
    {
        $this->assertCanMark($staff);
        if ($photo === null && config('cpms.attendance.selfie_required', true)) {
            throw ValidationException::withMessages(['photo' => 'Take a selfie to check in.']);
        }

        return DB::transaction(function () use ($staff, $photo, $where) {
            $today = today()->toDateString();
            $row = StaffAttendance::query()->where('staff_id', $staff->id)->whereDate('date', $today)->lockForUpdate()->first();

            if ($row && in_array($row->status, ['absent', 'leave', 'holiday'], true)) {
                throw ValidationException::withMessages(['status' => "Today is already marked {$row->status} by your manager."]);
            }
            if ($row && $row->check_in !== null) {
                throw ValidationException::withMessages(['status' => 'You have already checked in today.']);
            }

            $now = now();
            $late = $now->format('H:i') > (string) config('cpms.attendance.late_after', '10:00');
            $values = [
                'check_in' => $now->format('H:i:s'),
                'in_photo' => $photo?->store('attendance/'.$now->format('Y/m'), 'local'),
                'in_lat' => $where['lat'] ?? null,
                'in_lng' => $where['lng'] ?? null,
            ];

            if ($row) {
                // the manager had already ticked them present / half day: keep that, add the proof
                $row->update($values + ['source' => 'self']);

                return $row;
            }

            return StaffAttendance::create($values + [
                'staff_id' => $staff->id, 'date' => $today, 'source' => 'self',
                'status' => $late ? 'late' : 'present', 'recorded_by' => $staff->user_id,
            ]);
        });
    }

    /** @param  array{lat?: ?float, lng?: ?float}  $where */
    public function checkOut(Staff $staff, ?UploadedFile $photo, array $where = []): StaffAttendance
    {
        $this->assertCanMark($staff);

        return DB::transaction(function () use ($staff, $photo, $where) {
            $row = StaffAttendance::query()->where('staff_id', $staff->id)->whereDate('date', today()->toDateString())->lockForUpdate()->first();

            if (! $row || $row->check_in === null) {
                throw ValidationException::withMessages(['status' => 'Check in first.']);
            }
            if ($row->check_out !== null) {
                throw ValidationException::withMessages(['status' => 'You have already checked out today.']);
            }

            $now = now();
            $row->update([
                'check_out' => $now->format('H:i:s'),
                'out_photo' => $photo?->store('attendance/'.$now->format('Y/m'), 'local'),
                'out_lat' => $where['lat'] ?? null,
                'out_lng' => $where['lng'] ?? null,
            ]);

            return $row;
        });
    }

    private function assertCanMark(Staff $staff): void
    {
        if (! $staff->is_active || ! Staff::query()->whereKey($staff->id)->employedOn(today()->toDateString())->exists()) {
            throw ValidationException::withMessages(['status' => 'You are not on the staff list today.']);
        }
    }
}
