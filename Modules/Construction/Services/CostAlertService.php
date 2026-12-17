<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Modules\Construction\Models\Project;
use Modules\Core\Models\Building;
use Modules\Core\Notifications\Alert;

/**
 * Tells people when a line of a running project's budget is nearly used up (80%) or over (100%).
 * One alert per person per project per day.  Costs are only counted when the budget has been approved.
 */
class CostAlertService
{
    /** @var Collection<int, User>|null */
    private ?Collection $users = null;

    public function __construct(private readonly BudgetService $budgets, private readonly MaterialService $materials) {}

    /** @return array{projects: int, alerts: int} */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $out = ['projects' => 0, 'alerts' => 0];

        $projects = Project::query()->where('status', 'active')->whereHas('budget', fn ($q) => $q->where('status', 'approved'))->with('building:id,name')->get();

        foreach ($projects as $project) {
            $report = $this->budgets->report($project);
            $lines = collect($report['lines']);
            $over = $lines->where('state', 'over')->count();
            $near = $lines->where('state', 'warn')->count();

            if ($over + $near === 0) {
                continue;
            }
            $out['projects']++;

            $params = ['building' => $project->name, 'count' => $over + $near, 'over' => $over, 'code' => $project->code];
            $url = "/construction/projects/{$project->id}/budget";
            $day = $now->toDateString();

            $locals = $this->recipients($project, false);
            foreach ($locals->isEmpty() ? $this->recipients($project, true) : $locals as $user) {
                $out['alerts'] += $this->notify($user, new Alert('cons_budget', 'warn', $params, $url, "cons_budget:{$project->id}:$day:warn", $project->building_id)) ? 1 : 0;
            }

            if ($over > 0) {
                foreach ($this->recipients($project, true)->merge($this->manager($project)) as $user) {
                    $out['alerts'] += $this->notify($user, new Alert('cons_budget', 'critical', $params, $url, "cons_budget:{$project->id}:$day:critical", $project->building_id)) ? 1 : 0;
                }
            }
        }

        $out['alerts'] += $this->lowStock($now);

        return $out;
    }

    /** Site stock at or under the item's minimum: one alert per person per project per day. */
    private function lowStock(Carbon $now): int
    {
        $sent = 0;
        foreach (Project::query()->whereIn('status', ['active', 'on_hold'])->get() as $project) {
            $low = collect($this->materials->stockOverview($project))->where('low', true);
            if ($low->isEmpty()) {
                continue;
            }
            $params = ['building' => $project->name, 'count' => $low->count(), 'items' => $low->take(3)->pluck('name')->implode(', ')];
            $key = "cons_lowstock:{$project->id}:".$now->toDateString();
            $users = $this->users()
                ->filter(fn (User $u) => $u->can('construction.materials.view') && Building::query()->visibleTo($u)->whereKey($project->building_id)->exists())
                ->merge($this->manager($project))->unique('id');
            foreach ($users as $user) {
                $sent += $this->notify($user, new Alert('cons_lowstock', 'warn', $params, "/construction/projects/{$project->id}/materials", $key, $project->building_id)) ? 1 : 0;
            }
        }

        return $sent;
    }

    /** @return Collection<int, User> */
    private function users(): Collection
    {
        return $this->users ??= User::query()->where('is_active', true)->get();
    }

    /** The top (owner / general manager) or the people of the building who may see budgets. */
    private function recipients(Project $project, bool $top): Collection
    {
        $this->users ??= User::query()->where('is_active', true)->get();

        return $this->users->filter(function (User $u) use ($project, $top) {
            if (Building::seesAll($u) !== $top || ! $u->can('construction.budget.view')) {
                return false;
            }

            return $top || Building::query()->visibleTo($u)->whereKey($project->building_id)->exists();
        })->values();
    }

    private function manager(Project $project): Collection
    {
        $this->users ??= User::query()->where('is_active', true)->get();

        return $this->users->where('id', $project->project_manager_id)->filter(fn (User $u) => $u->can('construction.budget.view'))->values();
    }

    private function notify(User $user, Alert $alert): bool
    {
        if ($user->notifications()->where('data', 'like', '%"key":"'.$alert->key.'"%')->exists()) {
            return false;
        }
        $user->notify($alert);

        return true;
    }
}