<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\DashboardService;
use Modules\Construction\Services\WorkOrderService;

/** Construction home and the simple reports. */
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly BudgetService $budgets,
        private readonly WorkOrderService $orders,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Construction/Dashboard', $this->dashboard->for($request->user()));
    }

    /** Pick a project for progress / cost reports. */
    public function reportsIndex(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->limit(300)->get();

        return Inertia::render('Construction/Reports/Index', [
            'projects' => $projects->map(fn (Project $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'status' => $p->status,
                'progress' => (float) $p->progress,
                'budget_total' => (float) $p->budget_total,
            ])->values(),
        ]);
    }

    public function reports(Request $request, Project $project): Response
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);
        $tab = in_array($request->query('tab'), ['budget', 'material', 'contractor', 'labour', 'progress'], true) ? $request->query('tab') : 'progress';

        $payload = [
            'project' => ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status],
            'tab' => $tab,
        ];

        if ($tab === 'budget') {
            $r = $this->budgets->report($project);
            $payload['budget'] = ['lines' => $r['lines'], 'total' => $r['total'], 'contingency' => $r['contingency'], 'boq_total' => $r['boq_total']];
        } elseif ($tab === 'material') {
            $payload['material'] = $this->dashboard->materialReport($project);
        } elseif ($tab === 'contractor') {
            $rows = [];
            foreach (\Modules\Construction\Models\WorkOrder::query()->where('project_id', $project->id)->whereNotIn('status', ['draft', 'rejected', 'cancelled'])->with('vendor:id,name')->get() as $wo) {
                $s = $this->orders->summary($wo);
                $r = &$rows[$wo->vendor_id];
                $r ??= ['vendor' => $wo->vendor?->name, 'orders' => 0, 'total' => 0.0, 'billed' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'retention_held' => 0.0, 'committed' => 0.0];
                $r['orders']++;
                foreach (['total', 'billed', 'paid', 'unpaid', 'retention_held', 'committed'] as $k) {
                    $r[$k] += $s[$k];
                }
                unset($r);
            }
            $payload['contractor'] = collect($rows)->map(fn ($r) => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $r))->sortBy('vendor')->values();
        } elseif ($tab === 'labour') {
            $payload['labour'] = $this->dashboard->labourReport($project, $request->query('from'), $request->query('to'));
        } else {
            $payload['progress'] = $this->dashboard->progressReport($project);
        }

        return Inertia::render('Construction/Reports', $payload);
    }
}
