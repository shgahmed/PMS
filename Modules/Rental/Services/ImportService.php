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
    public const TYPES = ['units', 'tenants'];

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
    ];

    /** other names people use in their sheets => our column */
    private const ALIASES = [
        'building' => 'building_code', 'building_no' => 'building_code', 'floor_no' => 'floor', 'level' => 'floor', 'unit' => 'unit_no', 'flat_no' => 'unit_no',
        'rent' => 'base_rent', 'monthly_rent' => 'base_rent', 'service' => 'service_charge', 'size' => 'size_sqft', 'area' => 'size_sqft',
        'mobile' => 'phone', 'mobile_no' => 'phone', 'phone_no' => 'phone', 'tenant_name' => 'name', 'nid_no' => 'nid', 'address' => 'present_address',
    ];

    /** @return array{headers: list<string>, rows: list<array{line: int, values: array<string, string>}>} */
    public function parse(string $path): array
    {
        return CsvReader::read($path, self::ALIASES, self::MAX_ROWS);
    }

    /**
     * @return array{missing: list<string>, unknown: list<string>, rows: list<array{line: int, data: array<string, mixed>, errors: list<string>}>, ok: int, bad: int}
     */
    public function analyze(string $type, string $path, User $user): array
    {
        $this->assertType($type);
        $parsed = $this->parse($path);

        $columns = array_keys(self::COLUMNS[$type]);
        $required = array_keys(array_filter(self::COLUMNS[$type], fn ($c) => $c[0]));
        $missing = array_values(array_diff($required, $parsed['headers']));
        $unknown = array_values(array_diff($parsed['headers'], $columns));

        $rows = [];
        if ($missing === []) {
            $rows = $type === 'units' ? $this->analyzeUnits($parsed['rows'], $user) : $this->analyzeTenants($parsed['rows']);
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
        $created = DB::transaction(function () use ($type, $result, &$floors) {
            $n = 0;
            foreach ($result['rows'] as $row) {
                if ($row['errors'] !== []) {
                    continue;
                }
                $type === 'units' ? $this->createUnit($row['data'], $floors) : $this->createTenant($row['data']);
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
        $cols = self::COLUMNS[$type];
        $example = array_map(fn ($c) => $c[1], $cols);
        if ($type === 'units' && $buildingCode) {
            $example['building_code'] = $buildingCode;
        }

        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_keys($cols), ',', '"', '');
        fputcsv($out, array_values($example), ',', '"', '');

        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);   // BOM so Excel reads Bangla right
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
