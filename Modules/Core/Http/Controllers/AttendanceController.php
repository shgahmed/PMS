<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAttendance;

/** Daily attendance sheet of one building, and the month summary. */
class AttendanceController
{
    use ScopesBuildings;

    public function sheet(Request $request): Response
    {
        $buildings = $this->visibleBuildings($request)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']);
        $buildingId = $request->integer('building_id') ?: $buildings->first()?->id;
        $date = $this->date($request->string('date')->toString());

        $rows = [];
        if ($buildingId) {
            $this->authorizeBuilding($request, $buildingId);

            $marks = StaffAttendance::query()->whereDate('date', $date)
                ->whereIn('staff_id', Staff::query()->where('building_id', $buildingId)->select('id'))->get()->keyBy('staff_id');

            $rows = Staff::query()->where('building_id', $buildingId)->where('is_active', true)->employedOn($date)->orderBy('name')->get()
                ->map(fn (Staff $s) => [
                    'staff_id' => $s->id,
                    'code' => $s->code,
                    'name' => $s->name,
                    'designation' => $s->designation,
                    'status' => $marks[$s->id]->status ?? '',
                    'check_in' => isset($marks[$s->id]) ? substr((string) $marks[$s->id]->check_in, 0, 5) : '',
                    'check_out' => isset($marks[$s->id]) ? substr((string) $marks[$s->id]->check_out, 0, 5) : '',
                    'note' => $marks[$s->id]->note ?? '',
                    'attendance_id' => $marks[$s->id]->id ?? null,
                    'source' => $marks[$s->id]->source ?? null,
                    'in_photo' => ! empty($marks[$s->id]->in_photo),
                    'out_photo' => ! empty($marks[$s->id]->out_photo),
                    'in_lat' => isset($marks[$s->id]) && $marks[$s->id]->in_lat !== null ? (float) $marks[$s->id]->in_lat : null,
                    'in_lng' => isset($marks[$s->id]) && $marks[$s->id]->in_lng !== null ? (float) $marks[$s->id]->in_lng : null,
                ])->values();
        }

        return Inertia::render('Core/Staff/Attendance', [
            'rows' => $rows,
            'buildings' => $buildings,
            'buildingId' => $buildingId,
            'date' => $date,
            'statuses' => StaffAttendance::STATUSES,
            'today' => today()->toDateString(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer', 'exists:core_buildings,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'records' => ['required', 'array', 'max:500'],
            'records.*.staff_id' => ['required', 'integer', 'exists:core_staff,id'],
            'records.*.status' => ['nullable', Rule::in(StaffAttendance::STATUSES)],
            'records.*.check_in' => ['nullable', 'date_format:H:i'],
            'records.*.check_out' => ['nullable', 'date_format:H:i'],
            'records.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $this->authorizeBuilding($request, (int) $data['building_id']);
        $date = Carbon::parse($data['date'])->toDateString();

        // only people of this building who were employed on that day
        $allowed = Staff::query()->where('building_id', $data['building_id'])->employedOn($date)->pluck('id')->all();

        DB::transaction(function () use ($data, $date, $allowed, $request) {
            foreach ($data['records'] as $r) {
                abort_unless(in_array((int) $r['staff_id'], $allowed, true), 403);

                $existing = StaffAttendance::where('staff_id', $r['staff_id'])->whereDate('date', $date);

                if (empty($r['status'])) {
                    $existing->delete();   // cleared

                    continue;
                }

                $values = [
                    'status' => $r['status'],
                    'check_in' => ($r['check_in'] ?? null) ?: null,
                    'check_out' => ($r['check_out'] ?? null) ?: null,
                    'note' => ($r['note'] ?? null) ?: null,
                    'recorded_by' => $request->user()->id,
                ];

                ($row = $existing->first())
                    ? $row->update($values)
                    : StaffAttendance::create(['staff_id' => $r['staff_id'], 'date' => $date] + $values);
            }
        });

        return back()->with('success', 'Attendance saved.');
    }

    /** The selfie of a self check-in: the manager of the building, or the person themselves. */
    public function photo(Request $request, StaffAttendance $attendance, string $kind): BinaryFileResponse
    {
        $staff = Staff::findOrFail($attendance->staff_id);
        $own = $staff->user_id !== null && $staff->user_id === $request->user()->id;
        if (! $own) {
            abort_unless($request->user()->can('core.staff.manage'), 403);
            abort_unless($staff->building_id === null ? Building::seesAll($request->user()) : $this->visibleBuildings($request)->whereKey($staff->building_id)->exists(), 403);
        }

        $path = $kind === 'out' ? $attendance->out_photo : $attendance->in_photo;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path));
    }

    public function summary(Request $request): Response
    {
        $buildings = $this->visibleBuildings($request)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']);
        $buildingId = $request->integer('building_id') ?: $buildings->first()?->id;
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $request->string('month')->toString()) ? $request->string('month')->toString() : today()->format('Y-m');

        $rows = [];
        if ($buildingId) {
            $this->authorizeBuilding($request, $buildingId);

            $first = Carbon::createFromFormat('!Y-m', $month);
            $last = $first->copy()->endOfMonth();

            $counts = StaffAttendance::query()
                ->whereIn('staff_id', Staff::query()->where('building_id', $buildingId)->select('id'))
                ->whereDate('date', '>=', $first->toDateString())->whereDate('date', '<=', $last->toDateString())
                ->selectRaw('staff_id, status, COUNT(*) as n')->groupBy('staff_id', 'status')->get()->groupBy('staff_id');

            $rows = Staff::query()->where('building_id', $buildingId)
                ->whereDate('joined_on', '<=', $last->toDateString())
                ->where(fn ($w) => $w->whereNull('left_on')->orWhereDate('left_on', '>=', $first->toDateString()))
                ->orderBy('name')->get()
                ->map(function (Staff $s) use ($counts, $first, $last) {
                    $c = ($counts[$s->id] ?? collect())->pluck('n', 'status');
                    $from = $s->joined_on->copy()->max($first);
                    $to = ($s->left_on ?? $last)->copy()->min($last);
                    $service = max(0, (int) $from->diffInDays($to) + 1);

                    return ['staff_id' => $s->id, 'code' => $s->code, 'name' => $s->name]
                        + collect(StaffAttendance::STATUSES)->mapWithKeys(fn ($st) => [$st => (int) ($c[$st] ?? 0)])->all()
                        + ['unmarked' => max(0, $service - $c->sum())];
                })->values();
        }

        return Inertia::render('Core/Staff/AttendanceSummary', [
            'rows' => $rows,
            'buildings' => $buildings,
            'buildingId' => $buildingId,
            'month' => $month,
            'statuses' => StaffAttendance::STATUSES,
        ]);
    }

    private function date(string $value): string
    {
        try {
            $date = $value === '' ? today() : Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            $date = today();
        }

        return $date->gt(today()) ? today()->toDateString() : $date->toDateString();
    }
}
