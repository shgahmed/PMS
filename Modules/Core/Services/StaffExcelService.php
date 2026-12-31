<?php

namespace Modules\Core\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Staff;
use Modules\Core\Support\CsvReader;
use Modules\Core\Support\XlsxReader;
use Modules\Core\Support\XlsxWriter;

/** Staff list as an Excel workbook: export, template, and checked import. */
class StaffExcelService
{
    public const MAX_ROWS = 2000;

    /** column => [required, example] */
    public const COLUMNS = [
        'code' => [false, 'EMP-0001'],
        'name' => [true, 'Rahim'],
        'department' => [true, 'security'],
        'designation' => [true, 'guard'],
        'building_code' => [false, ''],
        'phone' => [false, '01700000000'],
        'nid' => [false, ''],
        'joined_on' => [true, '2026-01-01'],
        'left_on' => [false, ''],
        'is_active' => [false, '1'],
        'salary_type' => [false, 'monthly'],
        'base_salary' => [false, '12000'],
        'pay_adjustment' => [false, '0'],
        'pay_deduction' => [false, '0'],
        'pay_method' => [false, 'cash'],
        'pay_account' => [false, ''],
        'address' => [false, ''],
        'emergency_contact' => [false, ''],
        'notes' => [false, ''],
    ];

    private const ALIASES = [
        'staff_id' => 'code',
        'building' => 'building_code',
        'joined' => 'joined_on',
        'status' => 'is_active',
        'salary' => 'base_salary',
        'adjustment' => 'pay_adjustment',
        'deduction' => 'pay_deduction',
    ];

    private const DATES = ['joined_on', 'left_on'];

    private const PAY = ['salary_type', 'base_salary', 'pay_adjustment', 'pay_deduction', 'pay_method', 'pay_account'];

    public function __construct(
        private readonly MasterDataService $master,
        private readonly NumberSeries $numbers,
    ) {}

    public function template(): string
    {
        return (new XlsxWriter)->table('Staff', array_keys(self::COLUMNS), [array_map(fn ($c) => $c[1], self::COLUMNS)]);
    }

    /** @param  list<int>|null  $onlyIds */
    public function export(User $user, ?array $onlyIds = null): string
    {
        $canPay = $user->can('core.payroll.manage');
        $headers = $canPay ? array_keys(self::COLUMNS) : array_values(array_diff(array_keys(self::COLUMNS), self::PAY));
        $rows = [];

        $staff = Staff::query()->visibleTo($user)->with('building:id,code')
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('id', $onlyIds === [] ? [0] : $onlyIds))
            ->orderBy('name')->orderBy('id')->get();

        foreach ($staff as $member) {
            $row = [
                'code' => $member->code,
                'name' => $member->name,
                'department' => $member->department,
                'designation' => $member->designation,
                'building_code' => $member->building?->code,
                'phone' => $member->phone,
                'nid' => $member->nid,
                'joined_on' => $member->joined_on?->toDateString(),
                'left_on' => $member->left_on?->toDateString(),
                'is_active' => $member->is_active ? '1' : '0',
                'salary_type' => $member->salary_type,
                'base_salary' => $member->base_salary,
                'pay_adjustment' => $member->pay_adjustment,
                'pay_deduction' => $member->pay_deduction,
                'pay_method' => $member->pay_method,
                'pay_account' => $member->pay_account,
                'address' => $member->address,
                'emergency_contact' => $member->emergency_contact,
                'notes' => $member->notes,
            ];
            $rows[] = array_map(fn ($header) => $row[$header], $headers);
        }

        return (new XlsxWriter)->table('Staff', $headers, $rows);
    }

    /**
     * @return array{missing: list<string>, unknown: list<string>, rows: list<array{line: int, data: array<string, mixed>, errors: list<string>}>, ok: int, bad: int}
     */
    public function analyze(string $path, User $user): array
    {
        $parsed = $this->parse($path);
        $columns = array_keys(self::COLUMNS);
        $required = array_keys(array_filter(self::COLUMNS, fn ($c) => $c[0]));
        $missing = array_values(array_diff($required, $parsed['headers']));
        $unknown = array_values(array_diff($parsed['headers'], $columns));

        $rows = $missing === [] ? $this->analyzeRows($parsed['rows'], $user) : [];
        $ok = count(array_filter($rows, fn ($r) => $r['errors'] === []));

        return ['missing' => $missing, 'unknown' => $unknown, 'rows' => $rows, 'ok' => $ok, 'bad' => count($rows) - $ok];
    }

    /** @return array{created: int, skipped: int} */
    public function commit(string $path, User $user): array
    {
        $result = $this->analyze($path, $user);
        if ($result['missing'] !== []) {
            throw new InvalidArgumentException('The file has no '.implode(', ', $result['missing']).' column.');
        }

        $created = DB::transaction(function () use ($result) {
            $n = 0;
            foreach ($result['rows'] as $row) {
                if ($row['errors'] !== []) {
                    continue;
                }
                $this->create($row['data']);
                $n++;
            }

            return $n;
        });

        return ['created' => $created, 'skipped' => $result['bad']];
    }

    /** @return array{headers: list<string>, rows: list<array{line: int, values: array<string, string>}>} */
    private function parse(string $path): array
    {
        $parsed = str_ends_with(strtolower($path), '.xlsx')
            ? XlsxReader::read($path, self::ALIASES, self::MAX_ROWS)
            : CsvReader::read($path, self::ALIASES, self::MAX_ROWS);

        foreach ($parsed['rows'] as &$row) {
            foreach (self::DATES as $column) {
                if (isset($row['values'][$column])) {
                    $row['values'][$column] = $this->dateValue($row['values'][$column]);
                }
            }
        }

        return $parsed;
    }

    /**
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @return list<array{line: int, data: array<string, mixed>, errors: list<string>}>
     */
    private function analyzeRows(array $rows, User $user): array
    {
        $buildings = Building::query()->visibleTo($user)->get(['id', 'code', 'name'])->keyBy(fn ($b) => strtolower((string) $b->code));
        $departments = $this->lookup(MasterItem::TYPE_STAFF_DEPARTMENT);
        $designations = $this->lookup(MasterItem::TYPE_STAFF_DESIGNATION);
        $salaryTypes = $this->master->codes(MasterItem::TYPE_STAFF_SALARY_TYPE);
        $methods = array_values(array_diff($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD), ['petty_cash']));
        $canPay = $user->can('core.payroll.manage');
        $seesAll = Building::seesAll($user);
        $seen = [];
        $out = [];

        foreach ($rows as $row) {
            $v = $row['values'];
            $errors = [];

            $name = trim($v['name'] ?? '');
            if ($name === '') {
                $errors[] = 'Name is required.';
            }

            $department = $this->matchCode(trim($v['department'] ?? ''), $departments);
            if ($department === null) {
                $errors[] = 'Department must be one of the staff departments.';
            }

            $designation = $this->matchCode(trim($v['designation'] ?? ''), $designations);
            if ($designation === null) {
                $errors[] = 'Designation must be one of the staff designations.';
            }

            $buildingCode = trim($v['building_code'] ?? '');
            $buildingId = null;
            if ($buildingCode === '' || in_array(strtolower($buildingCode), ['head office', 'ho'], true)) {
                if (! $seesAll) {
                    $errors[] = 'Head-office staff can be imported only by someone who sees every building.';
                }
            } else {
                $building = $buildings->get(strtolower($buildingCode));
                if (! $building) {
                    $errors[] = 'Building code was not found.';
                } else {
                    $buildingId = $building->id;
                }
            }

            $joined = trim($v['joined_on'] ?? '');
            if ($joined === '' || ! $this->validDate($joined)) {
                $errors[] = 'Joined must be a date.';
            }
            $left = trim($v['left_on'] ?? '');
            if ($left !== '' && ! $this->validDate($left)) {
                $errors[] = 'Leaving date must be a date.';
            } elseif ($left !== '' && $this->validDate($joined) && $left < $joined) {
                $errors[] = 'Leaving date cannot be before the joined date.';
            }

            $active = $this->activeValue(trim($v['is_active'] ?? ''));
            if ($active === null) {
                $errors[] = 'Status must be 1 or 0.';
            }
            if ($left !== '') {
                $active = false;
            }

            $code = trim($v['code'] ?? '');
            if (mb_strlen($code) > 20) {
                $errors[] = 'Staff ID must be 20 characters or fewer.';
            }
            if (mb_strlen($name) > 120) {
                $errors[] = 'Name must be 120 characters or fewer.';
            }
            foreach (['phone' => 30, 'nid' => 30, 'address' => 255, 'emergency_contact' => 150, 'pay_account' => 60, 'notes' => 2000] as $field => $max) {
                if (mb_strlen(trim($v[$field] ?? '')) > $max) {
                    $errors[] = str_replace('_', ' ', ucfirst($field))." must be {$max} characters or fewer.";
                }
            }
            if ($code !== '') {
                $key = strtolower($code);
                if (isset($seen[$key])) {
                    $errors[] = "Staff ID {$code} is repeated in the file (line {$seen[$key]}).";
                }
                $seen[$key] ??= $row['line'];
                if (Staff::withTrashed()->where('code', $code)->exists()) {
                    $errors[] = "Staff ID {$code} already exists.";
                }
            }

            $salaryType = trim($v['salary_type'] ?? '') ?: 'monthly';
            $base = trim($v['base_salary'] ?? '');
            $adjustment = trim($v['pay_adjustment'] ?? '');
            $deduction = trim($v['pay_deduction'] ?? '');
            $method = trim($v['pay_method'] ?? '') ?: 'cash';
            if ($canPay) {
                if (! in_array($salaryType, $salaryTypes, true)) {
                    $errors[] = 'Pay type must be monthly or daily.';
                }
                foreach (['base_salary' => $base, 'pay_adjustment' => $adjustment, 'pay_deduction' => $deduction] as $label => $amount) {
                    if ($amount !== '' && (! is_numeric($amount) || (float) $amount < 0 || (float) $amount > 99999999)) {
                        $errors[] = str_replace('_', ' ', ucfirst($label)).' must be a number.';
                    }
                }
                if (! in_array($method, $methods, true)) {
                    $errors[] = 'Paid by must be a payment method.';
                }
            }

            $out[] = [
                'line' => $row['line'],
                'data' => [
                    'code' => $code !== '' ? $code : null,
                    'name' => $name,
                    'department' => $department,
                    'designation' => $designation,
                    'building_id' => $buildingId,
                    'building_code' => $buildingCode,
                    'phone' => $this->nullable($v['phone'] ?? ''),
                    'nid' => $this->nullable($v['nid'] ?? ''),
                    'joined_on' => $joined,
                    'left_on' => $this->nullable($left),
                    'is_active' => $active ?? true,
                    'salary_type' => $canPay ? $salaryType : 'monthly',
                    'base_salary' => $canPay && $base !== '' ? $base : 0,
                    'pay_adjustment' => $canPay && $adjustment !== '' ? $adjustment : 0,
                    'pay_deduction' => $canPay && $deduction !== '' ? $deduction : 0,
                    'pay_method' => $canPay ? $method : 'cash',
                    'pay_account' => $canPay ? $this->nullable($v['pay_account'] ?? '') : null,
                    'address' => $this->nullable($v['address'] ?? ''),
                    'emergency_contact' => $this->nullable($v['emergency_contact'] ?? ''),
                    'notes' => $this->nullable($v['notes'] ?? ''),
                ],
                'errors' => $errors,
            ];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data */
    private function create(array $data): void
    {
        $code = $data['code'];
        if (! $code) {
            $code = $this->numbers->next('staff');
        } else {
            $this->numbers->remember('staff', $code);
        }

        Staff::create([
            'code' => $code,
            'name' => $data['name'],
            'department' => $data['department'],
            'designation' => $data['designation'],
            'building_id' => $data['building_id'],
            'phone' => $data['phone'],
            'nid' => $data['nid'],
            'joined_on' => $data['joined_on'],
            'left_on' => $data['left_on'] ?: ($data['is_active'] ? null : today()->toDateString()),
            'is_active' => $data['is_active'],
            'salary_type' => $data['salary_type'],
            'base_salary' => $data['base_salary'],
            'pay_adjustment' => $data['pay_adjustment'],
            'pay_deduction' => $data['pay_deduction'],
            'pay_method' => $data['pay_method'],
            'pay_account' => $data['pay_account'],
            'address' => $data['address'],
            'emergency_contact' => $data['emergency_contact'],
            'notes' => $data['notes'],
        ]);
    }

    /** @return array<string, string> lowercase code or name => code */
    private function lookup(string $type): array
    {
        $map = [];
        foreach ($this->master->options($type) as $item) {
            $map[strtolower($item['code'])] = $item['code'];
            $map[strtolower($item['name'])] = $item['code'];
            if (! empty($item['name_bn'])) {
                $map[strtolower($item['name_bn'])] = $item['code'];
            }
        }

        return $map;
    }

    /** @param  array<string, string>  $map */
    private function matchCode(string $value, array $map): ?string
    {
        if ($value === '') {
            return null;
        }

        return $map[strtolower($value)] ?? null;
    }

    private function activeValue(string $value): ?bool
    {
        if ($value === '') {
            return true;
        }
        $value = strtolower($value);
        if (in_array($value, ['1', 'yes', 'active', 'true'], true)) {
            return true;
        }
        if (in_array($value, ['0', 'no', 'left', 'inactive', 'false'], true)) {
            return false;
        }

        return null;
    }

    private function dateValue(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }
        $serial = (float) $value;
        if ($serial < 20000 || $serial > 80000) {
            return $value;
        }

        return Carbon::create(1899, 12, 30)->addDays((int) $serial)->toDateString();
    }

    private function validDate(string $value): bool
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->format('Y-m-d') === $value;
        } catch (\Throwable) {
            return false;
        }
    }

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
