<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Core\Models\Building;
use Modules\Core\Models\Property;
use Modules\Core\Models\PropertyDocument;
use Modules\Core\Services\AttachedDocumentService;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttachedDocumentController extends Controller
{
    public function __construct(private readonly AttachedDocumentService $documents) {}

    public function store(Request $request, string $owner, int $id): RedirectResponse
    {
        [$targetOwner, $targetId] = $this->resolve($request, $owner, $id, true);
        $this->documents->store($targetOwner, $targetId, $this->documents->validated($request), $request->user());

        return back()->with('success', 'Documents saved.');
    }

    public function file(Request $request, string $owner, int $id, PropertyDocument $document): BinaryFileResponse
    {
        [$targetOwner, $targetId] = $this->resolve($request, $owner, $id, false);

        return $this->documents->file($targetOwner, $targetId, $document, $request->boolean('download'));
    }

    public function download(Request $request, string $owner, int $id): BinaryFileResponse
    {
        [$targetOwner, $targetId] = $this->resolve($request, $owner, $id, false);
        $code = match ($owner) {
            'building' => Building::query()->whereKey($id)->value('code'),
            'unit' => Unit::query()->whereKey($id)->value('unit_no'),
            default => Property::query()->whereKey($id)->value('code'),
        };

        return $this->documents->zip($targetOwner, $targetId, $code);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function resolve(Request $request, string $owner, int $id, bool $write): array
    {
        $user = $request->user();

        if ($owner === 'property') {
            abort_unless($user->can('core.properties.view'), 403);
            if ($write) {
                abort_unless($user->can('core.properties.manage') || $this->canAddProperty($user), 403);
            }
            $property = Property::query()->visibleTo($user)->findOrFail($id);

            return ['property', (int) $property->id];
        }

        if ($owner === 'building') {
            abort_unless($user->can('rental.buildings.view') || $user->can('core.properties.view'), 403);
            if ($write) {
                abort_unless($user->can('rental.buildings.manage') || $user->can('core.properties.add_building'), 403);
            }
            $building = Building::query()->visibleTo($user)->findOrFail($id);
            abort_unless($building->property_id, 404);

            return ['property', (int) $building->property_id];
        }

        if ($owner === 'unit') {
            abort_unless($user->can('rental.units.view') || $user->can('core.properties.units'), 403);
            if ($write) {
                abort_unless($user->can('rental.units.manage'), 403);
            }
            $unit = Unit::query()->findOrFail($id);
            abort_unless(Building::query()->visibleTo($user)->whereKey($unit->building_id)->exists(), 404);

            return ['unit', (int) $unit->id];
        }

        if ($owner === 'tenant') {
            abort_unless($user->can('rental.tenants.view'), 403);
            if ($write) {
                abort_unless($user->can('rental.tenants.manage'), 403);
            }
            $tenant = Tenant::query()->findOrFail($id);

            return ['tenant', (int) $tenant->id];
        }

        abort(404);
    }

    private function canAddProperty($user): bool
    {
        return $user->can('core.properties.add_land')
            || $user->can('core.properties.add_vehicle')
            || $user->can('core.properties.add_other')
            || $user->can('core.properties.add_building');
    }
}
