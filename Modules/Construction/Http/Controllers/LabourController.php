<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Labour;
use Modules\Construction\Models\LabourAttendance;
use Modules\Construction\Models\LabourPayment;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\LabourService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Site labour: register, daily attendance and wage sheets. */
class LabourController extends Controller
{
    public function __construct(private readonly LabourService $labour) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->limit(300)->get();

        return Inertia::render('Construction/Labour/Index', [
            'projects' => $projects->map(function (Project $p) {
                $s = $this->labour->snapshot($p);

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'workers' => $s['workers'], 'present_today' => $s['present_today'], 'owed' => $s['owed'], 'paid_month' => $s['paid_month'],
                ];
            })->values(),
            'canManage' => $request->user()->can('construction.labour.manage'),
        ]);
    }

    public function hub(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $date = $request->query('date', today()->toDateString());
        $workers = Labour::query()->where('project_id', $project->id)->orderByDesc('is_active')->orderBy('team')->orderBy('skill')->orderBy('name')->get();
        $map = $this->labour->dayMap($project, $date);
        $payments = LabourPayment::query()->where('project_id', $project->id)->orderByDesc('id')->limit(50)->get();

        return Inertia::render('Construction/Labour/Hub', [
            'project' => $this->projectInfo($project),
            'date' => $date,
            'skills' => Labour::SKILLS,
            'snapshot' => $this->labour->snapshot($project),
            'workers' => $workers->map(fn (Labour $w) => [
                'id' => $w->id, 'name' => $w->name, 'phone' => $w->phone, 'skill' => $w->skill, 'team' => $w->team,
                'daily_rate' => (float) $w->daily_rate, 'joined_on' => $w->joined_on?->toDateString(), 'left_on' => $w->left_on?->toDateString(),
                'is_active' => $w->is_active, 'notes' => $w->notes,
                'attendance' => $map[$w->id] ?? null,
            ])->values(),
            'payments' => $payments->map(fn (LabourPayment $p) => [
                'id' => $p->id, 'pay_no' => $p->pay_no, 'from' => $p->period_from->toDateString(), 'to' => $p->period_to->toDateString(),
                'status' => $p->status, 'total' => $p->total, 'paid_on' => $p->paid_on?->toDateString(),
            ])->values(),
            'canManage' => $request->user()->can('construction.labour.manage'),
            'today' => today()->toDateString(),
        ]);
    }

    public function storeWorker(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->labour->saveWorker($project, $this->validatedWorker($request), $request->user());

        return back()->with('success', 'Worker added.');
    }

    public function updateWorker(Request $request, Project $project, Labour $labour): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($labour->project_id === $project->id, 404);
        $this->labour->saveWorker($project, $this->validatedWorker($request), $request->user(), $labour);

        return back()->with('success', 'Worker saved.');
    }

    /** @return array<string, mixed> */
    private function validatedWorker(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'skill' => ['required', Rule::in(Labour::SKILLS)],
            'team' => ['nullable', 'string', 'max:60'],
            'daily_rate' => ['required', 'numeric', 'min:0', 'max:999999'],
            'joined_on' => ['nullable', 'date'],
            'left_on' => ['nullable', 'date', 'after_or_equal:joined_on'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:250'],
        ]);
    }

    public function mark(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'rows' => ['required', 'array', 'max:500'],
            'rows.*.labour_id' => ['required', 'integer'],
            'rows.*.status' => ['nullable', Rule::in(array_merge(LabourAttendance::STATUSES, ['']))],
            'rows.*.overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:12'],
            'rows.*.note' => ['nullable', 'string', 'max:120'],
        ]);
        $n = $this->labour->markDay($project, $data['date'], $data['rows'], $request->user());

        return redirect()->route('construction.projects.labour', [$project, 'date' => $data['date']])->with('success', "$n marked.");
    }

    public function previewPayment(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
        ]);
        $lines = $this->labour->earnings($project, $data['period_from'], $data['period_to']);

        return Inertia::render('Construction/Labour/PayPreview', [
            'project' => $this->projectInfo($project),
            'from' => $data['period_from'], 'to' => $data['period_to'],
            'lines' => collect($lines)->map(fn ($r) => [
                'labour_id' => $r['labour']->id, 'name' => $r['labour']->name, 'skill' => $r['labour']->skill, 'team' => $r['labour']->team,
                'daily_rate' => (float) $r['labour']->daily_rate, 'days_present' => $r['days_present'], 'days_half' => $r['days_half'],
                'overtime_hours' => $r['overtime_hours'], 'amount' => $r['amount'],
            ])->values(),
            'total' => round(array_sum(array_column($lines, 'amount')), 2),
        ]);
    }

    public function storePayment(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'notes' => ['nullable', 'string', 'max:250'],
        ]);
        $pay = $this->labour->createPayment($project, $data['period_from'], $data['period_to'], $request->user(), $data['notes'] ?? null);

        return redirect()->route('construction.projects.labour.payments.show', [$project, $pay])->with('success', 'Wage sheet made.');
    }

    public function showPayment(Request $request, Project $project, LabourPayment $payment): Response
    {
        $project = $this->visible($request, $project);
        abort_unless($payment->project_id === $project->id, 404);
        $payment->load(['lines.labour:id,name,skill,team', 'creator:id,name', 'payer:id,name']);

        return Inertia::render('Construction/Labour/Payment', [
            'project' => $this->projectInfo($project),
            'payment' => [
                'id' => $payment->id, 'pay_no' => $payment->pay_no, 'status' => $payment->status,
                'from' => $payment->period_from->toDateString(), 'to' => $payment->period_to->toDateString(),
                'total' => $payment->total, 'paid_on' => $payment->paid_on?->toDateString(), 'payment_method' => $payment->payment_method,
                'notes' => $payment->notes, 'by' => $payment->creator?->name, 'payer' => $payment->payer?->name,
                'has_signature' => (bool) $payment->signature_path, 'has_photo' => (bool) $payment->photo_path,
            ],
            'lines' => $payment->lines->map(fn ($l) => [
                'name' => $l->labour?->name, 'skill' => $l->labour?->skill, 'team' => $l->labour?->team,
                'days_present' => (float) $l->days_present, 'days_half' => (float) $l->days_half, 'overtime_hours' => (float) $l->overtime_hours,
                'daily_rate' => (float) $l->daily_rate, 'amount' => $l->amount,
            ])->values(),
            'methods' => LabourPayment::METHODS,
            'canManage' => $request->user()->can('construction.labour.manage'),
            'today' => today()->toDateString(),
        ]);
    }

    public function pay(Request $request, Project $project, LabourPayment $payment): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($payment->project_id === $project->id, 404);
        $data = $request->validate([
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'payment_method' => ['required', Rule::in(LabourPayment::METHODS)],
            'signature' => ['nullable', 'file', 'mimes:'.LabourPayment::PHOTO_MIMES, 'max:'.LabourPayment::PHOTO_KB],
            'photo' => ['nullable', 'file', 'mimes:'.LabourPayment::PHOTO_MIMES, 'max:'.LabourPayment::PHOTO_KB],
        ]);
        $this->labour->pay($payment, $data, $request->user(), $request->file('signature'), $request->file('photo'));

        return back()->with('success', 'Wages paid. The expense is in the books.');
    }

    public function cancelPayment(Request $request, Project $project, LabourPayment $payment): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($payment->project_id === $project->id, 404);
        $this->labour->cancelPayment($payment, $request->user());

        return redirect()->route('construction.projects.labour', $project)->with('success', 'Wage sheet cancelled.');
    }

    public function file(Request $request, Project $project, LabourPayment $payment, string $kind): StreamedResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($payment->project_id === $project->id, 404);
        $path = $kind === 'signature' ? $payment->signature_path : $payment->photo_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    /** @return array<string, mixed> */
    private function projectInfo(Project $project): array
    {
        return ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()];
    }
}
