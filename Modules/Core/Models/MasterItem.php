<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Support\Auditable;

/** One row in a master-data list (category, source, …) used by form dropdowns. */
class MasterItem extends Model
{
    use Auditable;

    public const TYPE_PROPERTY_CATEGORY = 'property_category';

    public const TYPE_DOCUMENT_CATEGORY = 'document_category';

    public const TYPE_INCOME_SOURCE = 'income_source';

    public const TYPE_BUILDING_TYPE = 'building_type';

    public const TYPE_PROPERTY_OWNERSHIP = 'property_ownership';

    public const TYPE_PROPERTY_LIFECYCLE = 'property_lifecycle';

    public const TYPE_LAND_UNIT = 'land_unit';

    public const TYPE_VEHICLE_FUEL = 'vehicle_fuel';

    public const TYPE_EXPENSE_PAYMENT_METHOD = 'expense_payment_method';

    public const TYPE_RENT_PAYMENT_METHOD = 'rent_payment_method';

    public const TYPE_VENDOR_TYPE = 'vendor_type';

    public const TYPE_STAFF_DESIGNATION = 'staff_designation';

    public const TYPE_STAFF_DEPARTMENT = 'staff_department';

    public const TYPE_STAFF_SALARY_TYPE = 'staff_salary_type';

    public const TYPE_COMPLAINT_CATEGORY = 'complaint_category';

    public const TYPE_COMPLAINT_PRIORITY = 'complaint_priority';

    public const TYPE_UNIT_TYPE = 'unit_type';

    public const TYPE_UNIT_CATEGORY = 'unit_category';

    public const TYPE_METER_TYPE = 'meter_type';

    public const TYPE_ASSET_CATEGORY = 'asset_category';

    public const TYPE_ASSET_DEPARTMENT = 'asset_department';

    public const TYPE_INVENTORY_UNIT = 'inventory_unit';

    public const TYPE_VENDOR_CONTRACT_TYPE = 'vendor_contract_type';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_PROPERTY_CATEGORY,
        self::TYPE_DOCUMENT_CATEGORY,
        self::TYPE_INCOME_SOURCE,
        self::TYPE_BUILDING_TYPE,
        self::TYPE_PROPERTY_OWNERSHIP,
        self::TYPE_PROPERTY_LIFECYCLE,
        self::TYPE_LAND_UNIT,
        self::TYPE_VEHICLE_FUEL,
        self::TYPE_EXPENSE_PAYMENT_METHOD,
        self::TYPE_RENT_PAYMENT_METHOD,
        self::TYPE_VENDOR_TYPE,
        self::TYPE_STAFF_DESIGNATION,
        self::TYPE_STAFF_DEPARTMENT,
        self::TYPE_STAFF_SALARY_TYPE,
        self::TYPE_COMPLAINT_CATEGORY,
        self::TYPE_COMPLAINT_PRIORITY,
        self::TYPE_UNIT_TYPE,
        self::TYPE_UNIT_CATEGORY,
        self::TYPE_METER_TYPE,
        self::TYPE_ASSET_CATEGORY,
        self::TYPE_ASSET_DEPARTMENT,
        self::TYPE_INVENTORY_UNIT,
        self::TYPE_VENDOR_CONTRACT_TYPE,
    ];

    protected $table = 'core_master_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_system' => 'boolean',
            'sort_order' => 'integer',
            'meta' => 'array',
        ];
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Label in the current (or given) locale. */
    public function label(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return ($locale === 'bn' && $this->name_bn) ? $this->name_bn : $this->name;
    }
}