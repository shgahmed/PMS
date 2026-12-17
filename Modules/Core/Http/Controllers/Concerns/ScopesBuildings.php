<?php

namespace Modules\Core\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Models\Building;

trait ScopesBuildings
{
    /** Buildings the current user may see. */
    protected function visibleBuildings(Request $request): Builder
    {
        return Building::query()->visibleTo($request->user());
    }

    protected function authorizeBuilding(Request $request, int $buildingId): void
    {
        abort_unless($this->visibleBuildings($request)->whereKey($buildingId)->exists(), 403);
    }
}
