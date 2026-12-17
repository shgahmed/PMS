<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\DailyReport;
use Modules\Construction\Models\LabourAttendance;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\ReportPhoto;
use Modules\Core\Notifications\Alert;

/**
 * The daily site report: what was done, who was there, what went wrong, and photos of the work.
 * The engineer fills it; the project manager reviews it.
 */
class SiteReportService
{
    /** @param  array<string, mixed>  $data */
    public function save(Project $project, array $data, User $user, ?DailyReport $report = null): DailyReport
    {
        if (! $project->isOpen() && ! $report) {
            throw ValidationException::withMessages(['project' => 'This project is not running.']);
        }

        return DB::transaction(function () use ($project, $data, $user, $report) {
            $date = Carbon::parse($data['report_date'] ?? today())->toDateString();
            if (Carbon::parse($date)->gt(today())) {
                throw ValidationException::withMessages(['report_date' => 'A report cannot be for a future day.']);
            }

            if ($report) {
                abort_unless($report->project_id === $project->id, 404);
                if (! $report->isEditable()) {
                    throw ValidationException::withMessages(['status' => 'Only a draft or returned report can be changed.']);
                }
            } else {
                $existing = DailyReport::query()->where('project_id', $project->id)->whereDate('report_date', $date)->first();
                if ($existing) {
                    if (! $existing->isEditable()) {
                        throw ValidationException::withMessages(['report_date' => 'A report for this day already exists.']);
                    }
                    $report = $existing;
                }
            }

            $weather = $data['weather'] ?? null;
            if ($weather && ! in_array($weather, DailyReport::WEATHER, true)) {
                throw ValidationException::withMessages(['weather' => 'Choose the weather.']);
            }

            $labourCount = array_key_exists('labour_count', $data) && $data['labour_count'] !== '' && $data['labour_count'] !== null
                ? (int) $data['labour_count']
                : LabourAttendance::query()->where('project_id', $project->id)->whereDate('date', $date)->whereIn('status', ['present', 'half'])->count();

            $fields = [
                'weather' => $weather,
                'work_done' => $data['work_done'] ?? null,
                'labour_count' => max(0, $labourCount),
                'labour_note' => $data['labour_note'] ?? null,
                'material_note' => $data['material_note'] ?? null,
                'issues' => $data['issues'] ?? null,
                'tomorrow_plan' => $data['tomorrow_plan'] ?? null,
            ];

            if ($report) {
                $report->update($fields + ['status' => 'draft', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);
            } else {
                $report = DailyReport::create($fields + [
                    'project_id' => $project->id, 'report_date' => $date, 'status' => 'draft', 'filled_by' => $user->id,
                ]);
            }

            return $report->refresh();
        });
    }

    /** @param  array{caption?: ?string, floor?: ?string, lat?: ?float, lng?: ?float, taken_at?: ?string}  $meta */
    public function addPhoto(DailyReport $report, UploadedFile $file, array $meta = []): ReportPhoto
    {
        if (! $report->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Photos can only be added to a draft or returned report.']);
        }

        return ReportPhoto::create([
            'report_id' => $report->id,
            'path' => $file->store('site-reports', 'local'),
            'caption' => $meta['caption'] ?? null,
            'floor' => $meta['floor'] ?? null,
            'lat' => $meta['lat'] ?? null,
            'lng' => $meta['lng'] ?? null,
            'taken_at' => ! empty($meta['taken_at']) ? Carbon::parse($meta['taken_at']) : now(),
        ]);
    }

    public function deletePhoto(ReportPhoto $photo): void
    {
        $report = $photo->report;
        if (! $report->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Photos of a sent report cannot be removed.']);
        }
        Storage::disk('local')->delete($photo->path);
        $photo->delete();
    }

    public function submit(DailyReport $report, User $user): DailyReport
    {
        return DB::transaction(function () use ($report, $user) {
            $report = DailyReport::query()->lockForUpdate()->with(['project', 'photos'])->findOrFail($report->id);
            if (! $report->isEditable()) {
                throw ValidationException::withMessages(['status' => 'This report was already sent.']);
            }
            if (! trim((string) $report->work_done)) {
                throw ValidationException::withMessages(['work_done' => 'Write what was done today.']);
            }
            if ($report->photos->count() < DailyReport::MIN_PHOTOS) {
                throw ValidationException::withMessages(['photos' => 'Add at least '.DailyReport::MIN_PHOTOS.' photos of the work.']);
            }

            $report->update(['status' => 'submitted', 'submitted_at' => now(), 'filled_by' => $report->filled_by ?: $user->id]);

            $project = $report->project;
            $manager = $project->project_manager_id ? User::query()->where('is_active', true)->find($project->project_manager_id) : null;
            if ($manager && $manager->id !== $user->id) {
                $key = "cons_sitereport:{$report->id}";
                if (! $manager->notifications()->where('data', 'like', '%"key":"'.$key.'"%')->exists()) {
                    $manager->notify(new Alert('cons_sitereport', 'warn',
                        ['building' => $project->name, 'date' => $report->report_date->toDateString()],
                        "/construction/projects/{$project->id}/site-reports/{$report->id}", $key, $project->building_id));
                }
            }

            return $report->refresh();
        });
    }

    public function review(DailyReport $report, bool $ok, ?string $note, User $by): DailyReport
    {
        return DB::transaction(function () use ($report, $ok, $note, $by) {
            $report = DailyReport::query()->lockForUpdate()->findOrFail($report->id);
            if ($report->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only a report that was sent can be reviewed.']);
            }
            if (! $ok && ! trim((string) $note)) {
                throw ValidationException::withMessages(['note' => 'Tell what should be corrected.']);
            }
            $report->update([
                'status' => $ok ? 'reviewed' : 'returned',
                'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note,
            ]);

            return $report->refresh();
        });
    }

    /** @return array{missing: int, submitted: int, reviewed: int, returned: int} */
    public function monthStats(Project $project, ?Carbon $month = null): array
    {
        $month ??= now();
        $days = $month->daysInMonth;
        $done = DailyReport::query()->where('project_id', $project->id)
            ->whereYear('report_date', $month->year)->whereMonth('report_date', $month->month)
            ->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $filled = (int) array_sum($done->all());
        $openDays = min($days, $month->isSameMonth(today()) ? today()->day : $days);

        return [
            'missing' => max(0, $openDays - $filled),
            'submitted' => (int) ($done['submitted'] ?? 0),
            'reviewed' => (int) ($done['reviewed'] ?? 0),
            'returned' => (int) ($done['returned'] ?? 0),
        ];
    }
}
