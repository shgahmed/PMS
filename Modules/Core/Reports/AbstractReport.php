<?php

namespace Modules\Core\Reports;

use App\Models\User;
use Modules\Core\Contracts\Report;
use Modules\Core\Models\Building;

abstract class AbstractReport implements Report
{
    public function group(): string
    {
        return 'financial';
    }

    public function filters(): array
    {
        return ['building', 'period'];
    }

    /** The period a report opens with, when it is not "this month so far": [from, to], or null. */
    public function defaultPeriod(): ?array
    {
        return null;
    }

    /** Ready-made periods to jump to (a financial year ...): list of [label, from, to]. */
    public function presets(): array
    {
        return [];
    }

    protected function col(string $key, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => __('reports.col.'.$key), 'type' => $type];
    }

    /**
     * The buildings a report may use: the one asked for (refused when the person may not see it) or every building he sees.
     *
     * @return list<int>
     */
    protected function buildingIds(User $user, ?string $selection): array
    {
        $visible = Building::query()->visibleTo($user);

        if ($selection === null || $selection === '' || $selection === 'head_office') {
            return $visible->pluck('core_buildings.id')->map(fn ($i) => (int) $i)->all();
        }

        abort_unless((clone $visible)->whereKey((int) $selection)->exists(), 403);

        return [(int) $selection];
    }

    /** Head-office figures (no building) belong to the report when the person sees everything and has not picked a building. */
    protected function withHeadOffice(User $user, ?string $selection): bool
    {
        abort_if($selection === 'head_office' && ! Building::seesAll($user), 403);

        return Building::seesAll($user) && ($selection === null || $selection === '' || $selection === 'head_office');
    }

    /** True when only the head office was asked for. */
    protected function onlyHeadOffice(?string $selection): bool
    {
        return $selection === 'head_office';
    }

    protected function headOfficeLabel(): string
    {
        return __('reports.head_office');
    }

    /** The localized name of a category / account that carries both names. */
    protected function named(?string $name, ?string $nameBn): string
    {
        return (app()->getLocale() === 'bn' && $nameBn) ? $nameBn : (string) $name;
    }
}