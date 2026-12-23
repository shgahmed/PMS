<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\Core\Models\Building;
use Modules\Core\Support\CsvReader;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;

/**
 * Bring units and tenants in from a spreadsheet saved as CSV (Excel: File > Save As > "CSV UTF-8").
 * Every row is checked first (analyze); only the good rows are created (commit), all in one transaction.
 */
class ImportService
{
    public const TYPES = ['units', 'tenants', 'buildings', 'land', 'vehicle', 'machine'];

    /** Permission for each button: type => [import permission, export permission]. */
    public const PERMISSIONS = [
        'units' => ['rental.units.import', 'rental.units.export'],
        'tenants' => ['rental.tenants.import', 'rental.tenants.export'],
        'buildings' => ['rental.buildings.import', 'rental.buildings.export'],
        'land' => ['core.properties.import_land', 'core.properties.export_land'],
        'vehicle' => ['core.properties.import_vehicle', 'core.properties.export_vehicle'],
        'machine' => ['core.properties.import_machine', 'core.properties.export_machine'],
    ];

    private const PROPERTY_COLUMNS = [
        'code' => [true, 'P-001'], 'name' => [true, 'Example property'], 'address' => [false, ''], 'area' => [false, ''],
        'ownership_type' => [false, 'own'], 'lifecycle_status' => [false, 'operational'],
        'total_investment_cost' => [false, '0'], 'notes' => [false, ''], 'is_active' => [false, '1'],
    ];

    public const MAX_ROWS = 2000;

    /** column => [required, example] */
    public const COLUMNS = [
        'units' => [
            'building_code' => [true, 'B1'], 'floor' => [true, '3'], 'unit_no' => [true, '3A'], 'type' => [false, 'flat'],
            'base_rent' => [true, '15000'], 'service_charge' => [false, '1500'], 'size_sqft' => [false, '1100'],
            'bedrooms' => [false, '3'], 'bathrooms' => [false, '2'], 'balconies' => [false, '2'], 'facing' => [false, 'South'],
            'furnishing' => [false, 'unfurnished'], 'status' => [false, 'vacant'], 'notes' => [false, ''],
        ],
        'tenants' => [
            'name' => [true, 'Abdul Karim'], 'phone' => [true, '01712345678'], 'type' => [false, 'family'], 'nid' => [false, '1234567890'],
            'father_name' => [false, ''], 'spouse_name' => [false, ''], 'alt_phone' => [false, ''], 'whatsapp' => [false, ''], 'email' => [false, ''],
            'permanent_address' => [false, ''], 'present_address' => [false, ''], 'occupation' => [false, 'Service'], 'workplace' => [false, ''],
            'emergency_contact' => [false, ''], 'reference_person' => [false, ''], 'notes' => [false, ''],
        ],
        'buildings' => [
            'code' => [true, 'B1'], 'name' => [true, 'Green House'], 'address' => [false, ''], 'area' => [false, ''],
            'type' => [false, 'residential'], 'floors_count' => [false, '3'], 'ownership_type' => [false, 'own'],
            'lifecycle_status' => [false, 'operational'], 'notes' => [false, ''], 'is_active' => [false, '1'],
        ],
        'land' => self::PROPERTY_COLUMNS + [
            'land_area' => [false, '5'], 'land_unit' => [false, 'katha'], 'plot_no' => [false, ''], 'dag_no' => [false, ''],
            'khatian_no' => [false, ''], 'mouza' => [false, ''], 'mutation_no' => [false, ''], 'mutation_on' => [false, ''],
            'holding_no' => [false, ''],
        ],
        'vehicle' => self::PROPERTY_COLUMNS + [
            'reg_no' => [false, ''], 'make' => [false, ''], 'model' => [false, ''], 'year' => [false, ''],
            'vin' => [false, ''], 'color' => [false, ''], 'fuel_type' => [false, 'petrol'],
            'fitness_expires_on' => [false, ''], 'tax_token_expires_on' => [false, ''], 'insurance_expires_on' => [false, ''],
        ],
        'machine' => self::PROPERTY_COLUMNS,
    ];

    public static function columns(string $type): array
    {
        $cols = self::COLUMNS[$type];
        if (in_array($type, ['land', 'vehicle', 'machine'], true)) {
            $cols['code'][1] = strtoupper($type).'-001';
            $cols['name'][1] = ucfirst($type).' example';
        }

        return $cols;
    }

    /** other names people use in their sheets => our column */
    private const ALIASES = [
        'building' => 'building_code', 'building_no' => 'building_code', 'floor_no' => 'floor', 'level' => 'floor', 'unit' => 'unit_no', 'flat_no' => 'unit_no',
        'rent' => 'base_rent', 'monthly_rent' => 'base_rent', 'service' => 'service_charge', 'size' => 'size_sqft', 'area' => 'size_sqft',
        'mobile' => 'phone', 'mobile_no' => 'phone', 'phone_no' => 'phone', 'tenant_name' => 'name', 'nid_no' => 'nid', 'address' => 'present_address',
    ];

    /** @return array{headers: list<string>, rows: list<array{line: int, values: array<string, string>}>} */
    public function parse(string $path, string $type = 'units'): array
    {
        $aliases = in_array($type, ['units', 'tenants'], true) ? self::ALIASES : [];

        return CsvReader::read($path, $aliases, self::MAX_ROWS);
    }

    /**
     * @return array{missing: list<string>, unknown: list<string>, rows: list<array{line: int, data: array<string, mixed>, errors: list<string>}>, ok: int, bad: int}
     */
    public function analyze(string $type, string $path, User $user): array
    {
        $this->assertType($type);
        $parsed = $this->parse($path, $type);

        $columns = array_keys(self::COLUMNS[$type]);
        $required = array_keys(array_filter(self::COLUMNS[$type], fn ($c) => $c[0]));
        $missing = array_values(array_diff($required, $parsed['headers']));
        $unknown = array_values(array_diff($parsed['headers'], $columns));

        $rows = [];
        if ($missing === []) {
            $rows = match ($type) {
                'units' => $this->analyzeUnits($parsed['rows'], $user),
                'tenants' => $this->analyzeTenants($parsed['rows']),
                'buildings' => $this->analyzeBuildings($parsed['rows']),
                default => $this->analyzeProperties($type, $parsed['rows']),
            };
        }

        $ok = count(array_filter($rows, fn ($r) => $r['errors'] === []));

        return ['missing' => $missing, 'unknown' => $unknown, 'rows' => $rows, 'ok' => $ok, 'bad' => count($rows) - $ok];
    }

    /** @return array{created: int, skipped: int, floors: int} */
    public function commit(string $type, string $path, User $user): array
    {
        $result = $this->analyze($type, $path, $user);
        if ($result['missing'] !== []) {
            throw new InvalidArgumentException('The file has no '.implode(', ', $result['missing']).' column.');
        }

        $floors = 0;
        $created = DB::transaction(function () use ($type, $result, &$floors, $user) {
            $n = 0;
            foreach ($result['rows'] as $row) {
                if ($row['errors'] !== []) {
                    continue;
                }
                match ($type) {
                    'units' => $this->createUnit($row['data'], $floors),
                    'tenants' => $this->createTenant($row['data']),
                    'buildings' => $this->createBuilding($row['data'], $user),
                    default => $this->createProperty($type, $row['data'], $user),
                };
                $n++;
            }

            return $n;
        });

        return ['created' => $created, 'skipped' => $result['bad'], 'floors' => $floors];
    }

    /** The file people fill in. */
    public function template(string $type, ?string $buildingCode = null): string
    {
        $this->assertType($type);
        $cols = self::columns($type);
        $example = array_map(fn ($c) => $c[1], $cols);
        if ($type === 'units' && $buildingCode) {
            $example['building_code'] = $buildingCode;
        }

        return $this->csv(array_keys($cols), [array_values($example)]);
    }

    /** @param list<string> $headers @param list<list<mixed>> $rows */
    private function csv(array $headers, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $headers, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, $row, ',', '"', '');
        }
        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);   // BOM so Excel reads Bangla right
    }

    /** Existing records in the same columns as the import file, so the file can be edited and imported again. */
    public function export(string $type, User $user): string
    {
        $this->assertType($type);
        $columns = array_keys(self::COLUMNS[$type]);
        $rows = [];

        if ($type === 'units') {
            $visible = Building::query()->visibleTo($user)->pluck('id');
            foreach (Unit::query()->whereIn('building_id', $visible)->with(['building:id,code', 'floor:id,level_no'])->orderBy('building_id')->orderBy('floor_id')->orderBy('unit_no')->get() as $unit) {
                $values = $unit->only($columns);
                $values['building_code'] = $unit->building?->code;
                $values['floor'] = $unit->floor?->level_no;
                $rows[] = array_map(fn ($c) => $values[$c] ?? '', $columns);
            }
        } elseif ($type === 'tenants') {
            foreach (Tenant::query()->orderBy('name')->get() as $tenant) {
                $rows[] = array_map(fn ($c) => $tenant->{$c} ?? '', $columns);
            }
        } elseif ($type === 'buildings') {
            foreach (Building::query()->visibleTo($user)->orderBy('code')->get() as $building) {
                $rows[] = array_map(fn ($c) => $c === 'is_active' ? ((int) (bool) $building->is_active) : ($building->{$c} ?? ''), $columns);
            }
        } else {
            foreach (\Modules\Core\Models\Property::query()->visibleTo($user)->where('kind', $type)->with(['land', 'vehicle'])->orderBy('code')->get() as $property) {
                $rows[] = array_map(function ($c) use ($property) {
                    if ($c === 'is_active') {
                        return (int) (bool) $property->is_active;
                    }
                    if (array_key_exists($c, $property->getAttributes())) {
                        return $property->{$c} ?? '';
                    }
                    $detail = $property->kind === 'land' ? $property->land : $property->vehicle;
                    $value = $detail?->{$c};
                    if ($value instanceof \DateTimeInterface) {
                        return $value->format('Y-m-d');
                    }

                    return $value ?? '';
                }, $columns);
            }
        }

        if ($rows === []) {
            return $this->template($type);
        }

        return $this->csv($columns, $rows);
    }

    // ---- units ---------------------------------------------------------------

    /** @param  list<array{line: int, values: array<string, string>}>  $rows */
    private function analyzeUnits(array $rows, User $user): array
    {
        $buildings = Building::query()->visibleTo($user)->get(['core_buildings.id', 'core_buildings.code'])->keyBy(fn ($b) => mb_strtolower($b->code));
        $floors = Floor::query()->whereIn('building_id', $buildings->pluck('id'))->get()->groupBy('building_id');
        $existing = Unit::withTrashed()->whereIn('building_id', $buildings->pluck('id'))->get(['building_id', 'unit_no'])
            ->mapWithKeys(fn ($u) => [$u->building_id.'|'.mb_strtolower($u->unit_no) => true])->all();

        $seen = [];
        $out = [];

        foreach ($rows as $r) {
            $v = $r['values'];
            $errors = [];

            $building = $buildings->get(mb_strtolower($v['building_code'] ?? ''));
            if (! $building) {
                $errors[] = ($v['building_code'] ?? '') === '' ? 'building_code is empty.' : "No building with code \"{$v['building_code']}\" that you can use.";
            }

            foreach (['base_rent', 'service_charge', 'size_sqft', 'bedrooms', 'bathrooms', 'balconies'] as $numeric) {
                if (isset($v[$numeric])) {
                    $v[$numeric] = str_replace([',', ' '], '', $this->digits($v[$numeric]));   // 15,000 and ১৫০০০ are fine
                }
            }
            if (isset($v['floor'])) {
                $v['floor'] = $this->digits($v['floor']);
            }

            $data = [
                'building_code' => $v['building_code'] ?? '', 'unit_no' => $v['unit_no'] ?? '', 'type' => strtolower($v['type'] ?? '') ?: 'flat',
                'base_rent' => $v['base_rent'] ?? '', 'service_charge' => ($v['service_charge'] ?? '') !== '' ? $v['service_charge'] : '0',
                'size_sqft' => $v['size_sqft'] ?? '', 'bedrooms' => $v['bedrooms'] ?? '', 'bathrooms' => $v['bathrooms'] ?? '', 'balconies' => $v['balconies'] ?? '',
                'facing' => $v['facing'] ?? '', 'furnishing' => strtolower($v['furnishing'] ?? '') ?: 'unfurnished', 'status' => strtolower($v['status'] ?? '') ?: 'vacant',
                'notes' => $v['notes'] ?? '',
            ];

            $validator = Validator::make($data, [
                'unit_no' => ['required', 'string', 'max:20'],
                'type' => ['required', Rule::in(Unit::TYPES)],
                'base_rent' => ['required', 'numeric', 'min:0', 'max:999999999'],
                'service_charge' => ['required', 'numeric', 'min:0', 'max:999999999'],
                'size_sqft' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
                'bedrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
                'bathrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
                'balconies' => ['nullable', 'integer', 'min:0', 'max:50'],
                'facing' => ['nullable', 'string', 'max:20'],
                'furnishing' => ['required', Rule::in(Unit::FURNISHING)],
                'status' => ['required', Rule::in(array_diff(Unit::STATUSES, ['occupied']))],   // "occupied" comes from a lease
                'notes' => ['nullable', 'string', 'max:2000'],
            ]);
            foreach ($validator->errors()->all() as $m) {
                $errors[] = $m;
            }

            $level = null;
            if ($building) {
                $level = $this->level($v['floor'] ?? '', $floors->get($building->id, collect()));
                if ($level === null) {
                    $errors[] = ($v['floor'] ?? '') === '' ? 'floor is empty.' : "Floor \"{$v['floor']}\" is not understood. Use 0 for ground, 1, 2 ..., -1 for basement.";
                }

                $key = $building->id.'|'.mb_strtolower($data['unit_no']);
                if ($data['unit_no'] !== '') {
                    if (isset($existing[$key])) {
                        $errors[] = "Unit {$data['unit_no']} already exists in {$building->code}.";
                    } elseif (isset($seen[$key])) {
                        $errors[] = "Unit {$data['unit_no']} is repeated in the file (line {$seen[$key]}).";
                    }
                    $seen[$key] ??= $r['line'];
                }
            }

            $data['building_id'] = $building?->id;
            $data['level_no'] = $level;
            $out[] = ['line' => $r['line'], 'data' => $data, 'errors' => $errors];
        }

        return $out;
    }

    /** Ground / G / 0 -> 0, 3 / 3rd -> 3, B1 / basement 1 / -1 -> -1, or the name of an existing floor. */
    private function level(string $value, $buildingFloors): ?int
    {
        $s = mb_strtolower(trim($value));
        if ($s === '') {
            return null;
        }
        if ($byName = $buildingFloors->first(fn ($f) => mb_strtolower($f->name) === $s)) {
            return (int) $byName->level_no;
        }
        if (in_array($s, ['g', 'ground', 'gf', 'ground floor'], true)) {
            return 0;
        }
        if (preg_match('/^(?:b|basement)\s*-?\s*(\d+)$/', $s, $m)) {
            return -(int) $m[1];
        }
        if (preg_match('/^(-?\d+)(?:st|nd|rd|th)?$/', $s, $m)) {
            $n = (int) $m[1];

            return $n >= -10 && $n <= 100 ? $n : null;
        }

        return null;
    }

    private function createUnit(array $d, int &$floorsCreated): void
    {
        $floor = Floor::query()->where('building_id', $d['building_id'])->where('level_no', $d['level_no'])->first();
        if (! $floor) {
            $floor = Floor::create(['building_id' => $d['building_id'], 'level_no' => $d['level_no'], 'name' => Floor::nameForLevel($d['level_no'])]);
            $floorsCreated++;
        }

        Unit::create([
            'building_id' => $d['building_id'], 'floor_id' => $floor->id, 'unit_no' => $d['unit_no'], 'type' => $d['type'],
            'size_sqft' => $d['size_sqft'] !== '' ? $d['size_sqft'] : null,
            'bedrooms' => $d['bedrooms'] !== '' ? $d['bedrooms'] : null, 'bathrooms' => $d['bathrooms'] !== '' ? $d['bathrooms'] : null,
            'balconies' => $d['balconies'] !== '' ? $d['balconies'] : null, 'facing' => $d['facing'] !== '' ? $d['facing'] : null,
            'base_rent' => $d['base_rent'], 'service_charge' => $d['service_charge'], 'furnishing' => $d['furnishing'], 'status' => $d['status'],
            'notes' => $d['notes'] !== '' ? $d['notes'] : null,
        ]);
    }

    // ---- tenants -------------------------------------------------------------

    /** @param  list<array{line: int, values: array<string, string>}>  $rows */
    private function analyzeTenants(array $rows): array
    {
        $existing = Tenant::withTrashed()->pluck('phone')->map(fn ($p) => $this->phoneKey($p))->flip()->all();
        $seen = [];
        $out = [];

        foreach ($rows as $r) {
            $v = $r['values'];
            $data = array_fill_keys(array_keys(self::COLUMNS['tenants']), '');
            foreach ($data as $k => $_) {
                $data[$k] = $v[$k] ?? '';
            }
            foreach (['phone', 'alt_phone', 'whatsapp', 'nid'] as $numeric) {
                $data[$numeric] = $this->digits($data[$numeric]);
            }
            $data['type'] = strtolower($data['type']) ?: 'family';

            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:150'],
                'phone' => ['required', 'string', 'max:30'],
                'type' => ['required', Rule::in(Tenant::TYPES)],
                'nid' => ['nullable', 'string', 'max:30'],
                'father_name' => ['nullable', 'string', 'max:150'],
                'spouse_name' => ['nullable', 'string', 'max:150'],
                'alt_phone' => ['nullable', 'string', 'max:30'],
                'whatsapp' => ['nullable', 'string', 'max:30'],
                'email' => ['nullable', 'email', 'max:150'],
                'permanent_address' => ['nullable', 'string', 'max:255'],
                'present_address' => ['nullable', 'string', 'max:255'],
                'occupation' => ['nullable', 'string', 'max:100'],
                'workplace' => ['nullable', 'string', 'max:150'],
                'emergency_contact' => ['nullable', 'string', 'max:200'],
                'reference_person' => ['nullable', 'string', 'max:200'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ]);
            $errors = $validator->errors()->all();

            $key = $this->phoneKey($data['phone']);
            if ($key !== '') {
                if (isset($existing[$key])) {
                    $errors[] = "A tenant with the phone {$data['phone']} already exists.";
                } elseif (isset($seen[$key])) {
                    $errors[] = "The phone {$data['phone']} is repeated in the file (line {$seen[$key]}).";
                }
                $seen[$key] ??= $r['line'];
            }

            $out[] = ['line' => $r['line'], 'data' => $data, 'errors' => $errors];
        }

        return $out;
    }

    /** 01712-345678, +8801712345678 and 8801712345678 are the same person. */
    private function phoneKey(?string $phone): string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);

        return strlen($d) >= 10 ? substr($d, -10) : $d;
    }

    private function createTenant(array $d): void
    {
        $fields = [];
        foreach ($d as $k => $v) {
            $fields[$k] = $v !== '' ? $v : null;
        }

        Tenant::create($fields + ['police_verification_status' => 'pending', 'blacklisted' => false]);
    }

    // ---- buildings and properties -------------------------------------------

    private function boolValue(string $value): ?bool
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return true;
        }
        if (in_array($value, ['1', 'yes', 'y', 'true', 'active'], true)) {
            return true;
        }
        if (in_array($value, ['0', 'no', 'n', 'false', 'inactive'], true)) {
            return false;
        }

        return null;
    }

    /** @param list<array{line: int, values: array<string, string>}> $rows */
    private function analyzeBuildings(array $rows): array
    {
        $master = app(\Modules\Core\Services\MasterDataService::class);
        $existing = Building::withTrashed()->pluck('code')->map(fn ($c) => mb_strtolower((string) $c))->flip()->all();
        $seen = [];
        $out = [];

        foreach ($rows as $r) {
            $v = $r['values'];
            $data = array_fill_keys(array_keys(self::COLUMNS['buildings']), '');
            foreach ($data as $k => $_) {
                $data[$k] = $v[$k] ?? '';
            }
            $data['type'] = strtolower($data['type']) ?: 'residential';
            $data['ownership_type'] = strtolower($data['ownership_type']) ?: 'own';
            $data['lifecycle_status'] = strtolower($data['lifecycle_status']) ?: 'operational';
            $data['floors_count'] = $this->digits($data['floors_count']);
            $active = $this->boolValue($data['is_active']);
            $errors = [];
            if ($active === null) {
                $errors[] = 'is_active must be 1 or 0.';
            }
            $data['is_active'] = $active ?? true;

            $validator = Validator::make($data, [
                'code' => ['required', 'string', 'max:20'],
                'name' => ['required', 'string', 'max:150'],
                'address' => ['nullable', 'string', 'max:255'],
                'area' => ['nullable', 'string', 'max:100'],
                'type' => ['required', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_BUILDING_TYPE))],
                'floors_count' => ['nullable', 'integer', 'min:0', 'max:100'],
                'ownership_type' => ['required', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_PROPERTY_OWNERSHIP))],
                'lifecycle_status' => ['required', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_PROPERTY_LIFECYCLE))],
                'notes' => ['nullable', 'string', 'max:2000'],
            ]);
            $errors = array_merge($errors, $validator->errors()->all());

            $key = mb_strtolower($data['code']);
            if ($key !== '') {
                if (isset($existing[$key])) {
                    $errors[] = "Building {$data['code']} already exists.";
                } elseif (isset($seen[$key])) {
                    $errors[] = "Building code {$data['code']} is repeated in the file (line {$seen[$key]}).";
                }
                $seen[$key] ??= $r['line'];
            }

            $out[] = ['line' => $r['line'], 'data' => $data, 'errors' => $errors];
        }

        return $out;
    }

    private function createBuilding(array $d, User $user): void
    {
        $floorsCount = $d['floors_count'] !== '' ? (int) $d['floors_count'] : 0;
        $building = Building::create([
            'org_id' => \Modules\Core\Models\Organization::current()->id,
            'code' => $d['code'],
            'name' => $d['name'],
            'address' => $d['address'] !== '' ? $d['address'] : null,
            'area' => $d['area'] !== '' ? $d['area'] : null,
            'type' => $d['type'],
            'floors_count' => $floorsCount,
            'ownership_type' => $d['ownership_type'],
            'lifecycle_status' => $d['lifecycle_status'],
            'notes' => $d['notes'] !== '' ? $d['notes'] : null,
            'is_active' => $d['is_active'],
        ]);

        for ($level = 0; $level < $floorsCount; $level++) {
            Floor::create(['building_id' => $building->id, 'level_no' => $level, 'name' => Floor::nameForLevel($level)]);
        }
        \Modules\Core\Models\Store::create(['name' => $building->name.' Store', 'building_id' => $building->id]);

        if (! Building::query()->visibleTo($user)->whereKey($building->id)->exists()) {
            $user->buildings()->attach($building->id);
        }
        if ($building->property_id) {
            $user->properties()->syncWithoutDetaching([$building->property_id]);
        }
    }

    /** @param list<array{line: int, values: array<string, string>}> $rows */
    private function analyzeProperties(string $kind, array $rows): array
    {
        $master = app(\Modules\Core\Services\MasterDataService::class);
        $existing = \Modules\Core\Models\Property::withTrashed()->pluck('code')->map(fn ($c) => mb_strtolower((string) $c))->flip()->all();
        $seen = [];
        $out = [];

        foreach ($rows as $r) {
            $v = $r['values'];
            $data = array_fill_keys(array_keys(self::COLUMNS[$kind]), '');
            foreach ($data as $k => $_) {
                $data[$k] = $v[$k] ?? '';
            }
            $data['ownership_type'] = strtolower($data['ownership_type']) ?: 'own';
            $data['lifecycle_status'] = strtolower($data['lifecycle_status']) ?: 'operational';
            $data['total_investment_cost'] = str_replace([',', ' '], '', $this->digits($data['total_investment_cost']));
            if ($data['total_investment_cost'] === '') {
                $data['total_investment_cost'] = '0';
            }
            $active = $this->boolValue($data['is_active']);
            $errors = [];
            if ($active === null) {
                $errors[] = 'is_active must be 1 or 0.';
            }
            $data['is_active'] = $active ?? true;

            $rules = [
                'code' => ['required', 'string', 'max:20'],
                'name' => ['required', 'string', 'max:150'],
                'address' => ['nullable', 'string', 'max:255'],
                'area' => ['nullable', 'string', 'max:100'],
                'ownership_type' => ['required', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_PROPERTY_OWNERSHIP))],
                'lifecycle_status' => ['required', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_PROPERTY_LIFECYCLE))],
                'total_investment_cost' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ];

            if ($kind === 'land') {
                $data['land_area'] = str_replace([',', ' '], '', $this->digits($data['land_area']));
                $data['land_unit'] = strtolower($data['land_unit']);
                $rules += [
                    'land_area' => ['nullable', 'numeric', 'min:0'],
                    'land_unit' => ['nullable', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_LAND_UNIT))],
                    'plot_no' => ['nullable', 'string', 'max:50'],
                    'dag_no' => ['nullable', 'string', 'max:80'],
                    'khatian_no' => ['nullable', 'string', 'max:80'],
                    'mouza' => ['nullable', 'string', 'max:120'],
                    'mutation_no' => ['nullable', 'string', 'max:80'],
                    'mutation_on' => ['nullable', 'date'],
                    'holding_no' => ['nullable', 'string', 'max:80'],
                ];
            }
            if ($kind === 'vehicle') {
                $data['fuel_type'] = strtolower($data['fuel_type']);
                $data['year'] = $this->digits($data['year']);
                $rules += [
                    'reg_no' => ['nullable', 'string', 'max:40'],
                    'make' => ['nullable', 'string', 'max:60'],
                    'model' => ['nullable', 'string', 'max:60'],
                    'year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
                    'vin' => ['nullable', 'string', 'max:40'],
                    'color' => ['nullable', 'string', 'max:40'],
                    'fuel_type' => ['nullable', Rule::in($master->codes(\Modules\Core\Models\MasterItem::TYPE_VEHICLE_FUEL))],
                    'fitness_expires_on' => ['nullable', 'date'],
                    'tax_token_expires_on' => ['nullable', 'date'],
                    'insurance_expires_on' => ['nullable', 'date'],
                ];
            }

            $errors = array_merge($errors, Validator::make($data, $rules)->errors()->all());

            $key = mb_strtolower($data['code']);
            if ($key !== '') {
                if (isset($existing[$key])) {
                    $errors[] = "Property {$data['code']} already exists.";
                } elseif (isset($seen[$key])) {
                    $errors[] = "Property code {$data['code']} is repeated in the file (line {$seen[$key]}).";
                }
                $seen[$key] ??= $r['line'];
            }

            $out[] = ['line' => $r['line'], 'data' => $data, 'errors' => $errors];
        }

        return $out;
    }

    private function createProperty(string $kind, array $d, User $user): void
    {
        $data = [
            'kind' => $kind,
            'code' => $d['code'],
            'name' => $d['name'],
            'address' => $d['address'] !== '' ? $d['address'] : null,
            'area' => $d['area'] !== '' ? $d['area'] : null,
            'ownership_type' => $d['ownership_type'],
            'lifecycle_status' => $d['lifecycle_status'],
            'notes' => $d['notes'] !== '' ? $d['notes'] : null,
            'is_active' => $d['is_active'],
            'total_investment_cost' => $d['total_investment_cost'],
        ];
        $detail = [];
        foreach ($d as $key => $value) {
            if (! array_key_exists($key, self::PROPERTY_COLUMNS)) {
                $detail[$key] = $value !== '' ? $value : null;
            }
        }

        app(\Modules\Core\Services\PropertyService::class)->create($data, $detail, $user);
    }

    /** Bangla digits to 0-9. */
    private function digits(string $s): string
    {
        return strtr($s, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
    }

    private function assertType(string $type): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Unknown import type.');
        }
    }
}
