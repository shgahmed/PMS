<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAttendance;
use Modules\Core\Services\SelfAttendanceService;

/** The phone screen of a staff member: check in / out, and the last days. */
class MyAttendanceController
{
    public function __construct(private readonly SelfAttendanceService $service) {}

    private function staff(Request $request): ?Staff
    {
        return Staff::query()->where('user_id', $request->user()->id)->where('is_active', true)->first();
    }

    public function show(Request $request): Response
    {
        $staff = $this->staff($request);
        $today = $staff ? StaffAttendance::where('staff_id', $staff->id)->whereDate('date', today()->toDateString())->first() : null;

        return Inertia::render('Core/Staff/MyAttendance', [
            'staff' => $staff ? $staff->only(['id', 'code', 'name', 'designation']) + ['building' => $staff->building?->name] : null,
            'today' => $today ? [
                'status' => $today->status, 'check_in' => $today->check_in ? substr($today->check_in, 0, 5) : null,
                'check_out' => $today->check_out ? substr($today->check_out, 0, 5) : null, 'source' => $today->source,
                'locked' => in_array($today->status, ['absent', 'leave', 'holiday'], true),
            ] : null,
            'history' => $staff ? StaffAttendance::where('staff_id', $staff->id)->whereDate('date', '<', today()->toDateString())
                ->orderByDesc('date')->limit(10)->get()->map(fn ($a) => [
                    'date' => $a->date->toDateString(), 'status' => $a->status,
                    'check_in' => $a->check_in ? substr($a->check_in, 0, 5) : null, 'check_out' => $a->check_out ? substr($a->check_out, 0, 5) : null,
                ]) : [],
            'lateAfter' => config('cpms.attendance.late_after', '10:00'),
            'selfieRequired' => (bool) config('cpms.attendance.selfie_required', true),
            'dateLabel' => today()->toDateString(),
        ]);
    }

    public function checkIn(Request $request): RedirectResponse
    {
        $staff = $this->staff($request);
        abort_unless($staff, 403);

        $this->service->checkIn($staff, $request->file('photo'), $this->where($request));

        return back()->with('success', 'Checked in. Have a good day!');
    }

    public function checkOut(Request $request): RedirectResponse
    {
        $staff = $this->staff($request);
        abort_unless($staff, 403);

        $this->service->checkOut($staff, $request->file('photo'), $this->where($request));

        return back()->with('success', 'Checked out. See you tomorrow!');
    }

    /** @return array{lat: ?float, lng: ?float} */
    private function where(Request $request): array
    {
        $data = $request->validate([
            'photo' => ['nullable', 'image', 'max:8192'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        return ['lat' => isset($data['lat']) ? (float) $data['lat'] : null, 'lng' => isset($data['lng']) ? (float) $data['lng'] : null];
    }
}
