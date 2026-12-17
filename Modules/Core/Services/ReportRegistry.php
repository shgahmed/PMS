<?php

namespace Modules\Core\Services;

use App\Models\User;
use Modules\Core\Contracts\Report;

/** The reports of the report center, added by the modules that switched on. */
class ReportRegistry
{
    /** @var array<string, Report> */
    private array $reports = [];

    public function register(Report $report): void
    {
        $this->reports[$report->key()] = $report;
    }

    public function find(string $key): ?Report
    {
        return $this->reports[$key] ?? null;
    }

    /** @return list<Report> the reports this person may open */
    public function visibleTo(User $user): array
    {
        return array_values(array_filter($this->reports, fn (Report $r) => $user->can($r->permission())));
    }
}