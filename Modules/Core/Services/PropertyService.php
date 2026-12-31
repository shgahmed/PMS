<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Models\Land;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Property;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vehicle;

/** Create / update portfolio properties and their kind-specific detail rows. */
class PropertyService
{
    public function __construct(private readonly MasterDataService $master) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $detail  land / vehicle / building-extra fields
     */
    public function create(array $data, array $detail, User $by): Property
    {
        $kind = $data['kind'] ?? 'other';
        if (! in_array($kind, $this->master->codes(MasterItem::TYPE_PROPERTY_CATEGORY), true)) {
            throw ValidationException::withMessages(['kind' => 'Unknown property kind.']);
        }

        return DB::transaction(function () use ($data, $detail, $by, $kind) {
            $orgId = Organization::current()->id;
            $property = Property::create([
                'org_id' => $orgId,
                'code' => $data['code'],
                'name' => $data['name'],
                'kind' => $kind,
                'address' => $data['address'] ?? null,
                'area' => $data['area'] ?? null,
                'ownership_type' => $data['ownership_type'] ?? 'own',
                'lifecycle_status' => $data['lifecycle_status'] ?? 'operational',
                'notes' => $data['notes'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'total_investment_cost' => $data['total_investment_cost'] ?? 0,
            ]);

            match ($kind) {
                'building' => $this->makeBuilding($property, $detail, $by),
                'land' => Land::create(['property_id' => $property->id] + $this->landFields($detail)),
                'vehicle' => Vehicle::create(['property_id' => $property->id] + $this->vehicleFields($detail)),
                default => null,
            };

            if (! Property::query()->visibleTo($by)->whereKey($property->id)->exists()) {
                $by->properties()->attach($property->id);
            }

            return $property->fresh(['building', 'land', 'vehicle']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $detail
     */
    public function update(Property $property, array $data, array $detail): Property
    {
        return DB::transaction(function () use ($property, $data, $detail) {
            $property->update([
                'code' => $data['code'] ?? $property->code,
                'name' => $data['name'] ?? $property->name,
                'address' => array_key_exists('address', $data) ? $data['address'] : $property->address,
                'area' => array_key_exists('area', $data) ? $data['area'] : $property->area,
                'ownership_type' => $data['ownership_type'] ?? $property->ownership_type,
                'lifecycle_status' => $data['lifecycle_status'] ?? $property->lifecycle_status,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $property->notes,
                'is_active' => $data['is_active'] ?? $property->is_active,
                'total_investment_cost' => array_key_exists('total_investment_cost', $data) ? ($data['total_investment_cost'] ?? 0) : $property->total_investment_cost,
            ]);

            // kind never changes after create
            if ($property->kind === 'land') {
                $property->land()->updateOrCreate(['property_id' => $property->id], $this->landFields($detail));
            } elseif ($property->kind === 'vehicle') {
                $property->vehicle()->updateOrCreate(['property_id' => $property->id], $this->vehicleFields($detail));
            } elseif ($property->kind === 'building' && $property->building) {
                $property->building->updateWithoutPropertySync([
                    'code' => $property->code,
                    'name' => $property->name,
                    'address' => $property->address,
                    'area' => $property->area,
                    'ownership_type' => $property->ownership_type,
                    'lifecycle_status' => $property->lifecycle_status,
                    'notes' => $property->notes,
                    'is_active' => $property->is_active,
                    'type' => $detail['type'] ?? $property->building->type,
                ]);
            }

            return $property->fresh(['building', 'land', 'vehicle']);
        });
    }

    public function delete(Property $property): void
    {
        DB::transaction(function () use ($property) {
            if ($property->kind === 'building' && $property->building) {
                if (class_exists(\Modules\Rental\Models\Unit::class)
                    && \Modules\Rental\Models\Unit::withTrashed()->where('building_id', $property->building->id)->exists()) {
                    throw ValidationException::withMessages(['property' => 'This building has units and cannot be deleted. Archive it instead.']);
                }
                if (class_exists(\Modules\Rental\Models\Floor::class)) {
                    \Modules\Rental\Models\Floor::where('building_id', $property->building->id)->delete();
                }
                $property->building->delete(); // soft-deletes matching Property via Building::deleted
                return;
            }
            $property->land()?->delete();
            $property->vehicle()?->delete();
            $property->delete();
        });
    }

    /**
     * Ensure a Building row always has a matching Property (for legacy create paths).
     *
     * @param  array<string, mixed>  $attrs  building attributes already set
     */
    public function ensureForBuilding(Building $building): Property
    {
        if ($building->property_id) {
            return Property::query()->findOrFail($building->property_id);
        }

        $property = Property::create([
            'org_id' => $building->org_id,
            'code' => $building->code,
            'name' => $building->name,
            'kind' => 'building',
            'address' => $building->address,
            'area' => $building->area,
            'lat' => $building->lat,
            'lng' => $building->lng,
            'ownership_type' => $building->ownership_type ?? 'own',
            'owner_share' => $building->owner_share,
            'lifecycle_status' => $building->lifecycle_status ?? 'operational',
            'total_investment_cost' => $building->total_investment_cost ?? 0,
            'notes' => $building->notes,
            'is_active' => $building->is_active ?? true,
        ]);

        $building->property_id = $property->id;
        $building->saveQuietly();

        return $property;
    }

    /** Push shared Building fields onto its Property. */
    public function syncFromBuilding(Building $building): void
    {
        if (! $building->property_id) {
            $this->ensureForBuilding($building);

            return;
        }

        Property::query()->whereKey($building->property_id)->update([
            'code' => $building->code,
            'name' => $building->name,
            'address' => $building->address,
            'area' => $building->area,
            'lat' => $building->lat,
            'lng' => $building->lng,
            'ownership_type' => $building->ownership_type ?? 'own',
            'owner_share' => $building->owner_share ? json_encode($building->owner_share) : null,
            'lifecycle_status' => $building->lifecycle_status ?? 'operational',
            'total_investment_cost' => $building->total_investment_cost ?? 0,
            'notes' => $building->notes,
            'is_active' => $building->is_active ?? true,
            'updated_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $detail */
    private function makeBuilding(Property $property, array $detail, User $by): Building
    {
        $floorsCount = (int) ($detail['floors_count'] ?? 0);

        $building = Building::withoutEvents(function () use ($property, $detail) {
            return Building::create([
                'org_id' => $property->org_id,
                'property_id' => $property->id,
                'code' => $property->code,
                'name' => $property->name,
                'address' => $property->address,
                'area' => $property->area,
                'type' => $detail['type'] ?? 'residential',
                'floors_count' => $detail['floors_count'] ?? null,
                'ownership_type' => $property->ownership_type,
                'lifecycle_status' => $property->lifecycle_status,
                'notes' => $property->notes,
                'is_active' => $property->is_active,
            ]);
        });

        if ($floorsCount > 0 && class_exists(\Modules\Rental\Models\Floor::class)) {
            for ($level = 0; $level < $floorsCount; $level++) {
                \Modules\Rental\Models\Floor::create([
                    'building_id' => $building->id,
                    'level_no' => $level,
                    'name' => \Modules\Rental\Models\Floor::nameForLevel($level),
                ]);
            }
        }

        if (class_exists(Store::class)) {
            Store::create(['name' => $building->name.' Store', 'building_id' => $building->id]);
        }

        if (! Building::query()->visibleTo($by)->whereKey($building->id)->exists()) {
            $by->buildings()->attach($building->id);
            $by->properties()->syncWithoutDetaching([$property->id]);
        }

        return $building;
    }

    /** @param  array<string, mixed>  $detail @return array<string, mixed> */
    private function landFields(array $detail): array
    {
        return [
            'land_area' => $detail['land_area'] ?? null,
            'land_unit' => $detail['land_unit'] ?? null,
            'plot_no' => $detail['plot_no'] ?? null,
            'dag_no' => $detail['dag_no'] ?? null,
            'khatian_no' => $detail['khatian_no'] ?? null,
            'mouza' => $detail['mouza'] ?? null,
            'mutation_no' => $detail['mutation_no'] ?? null,
            'mutation_on' => $detail['mutation_on'] ?? null,
            'holding_no' => $detail['holding_no'] ?? null,
        ];
    }

    /** @param  array<string, mixed>  $detail @return array<string, mixed> */
    private function vehicleFields(array $detail): array
    {
        return [
            'reg_no' => $detail['reg_no'] ?? null,
            'make' => $detail['make'] ?? null,
            'model' => $detail['model'] ?? null,
            'year' => $detail['year'] ?? null,
            'vin' => $detail['vin'] ?? null,
            'color' => $detail['color'] ?? null,
            'fuel_type' => $detail['fuel_type'] ?? null,
            'fitness_expires_on' => $detail['fitness_expires_on'] ?? null,
            'tax_token_expires_on' => $detail['tax_token_expires_on'] ?? null,
            'insurance_expires_on' => $detail['insurance_expires_on'] ?? null,
        ];
    }
}
