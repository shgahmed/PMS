<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\Staff;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Support\CsvReader;
use Modules\Core\Support\XlsxReader;
use Modules\Core\Support\XlsxWriter;
use Modules\Rental\Models\Asset;

/** Asset register as an Excel workbook: export, template, and checked import. */
class AssetExcelService
{
    public const MAX_ROWS = 2000;

    /** column => [required, example] */
    public const COLUMNS = [
        'building_code' => [true, 'B1'],
        'department' => [true, 'electrical'],
        'category' => [true, 'lift'],
        'code' => [false, 'EL-01'],
        'brand' => [false, ''],
        'model' => [false, ''],
        'serial_no' => [false, ''],
        'specification' => [false, ''],
        'purchase_date' => [false, '2026-01-15'],
        'purchase_price' => [false, ''],
        'purchase_requisition' => [false, ''],
        'warranty_until' => [false, ''],
        'vendor' => [false, ''],
        'staff_id' => [false, ''],
        'status' => [false, 'active'],
        'notes' => [false, ''],
    ];

    private const ALIASES = [
        'building' => 'building_code',
        'type' => 'category',
        'purchase' => 'purchase_date',
        'installed_on' => 'purchase_date',
        'price' => 'purchase_price',
        'requisition' => 'purchase_requisition',
        'po_no' => 'purchase_requisition',
        'service_vendor' => 'vendor',
        'staff' => 'staff_id',
        'staff_code' => 'staff_id',
    ];

    private const DATES = ['purchase_date', 'warranty_until'];

    public function __construct(private readonly MasterDataService $master) {}

    public function template(?string $buildingCode = null): string
    {
        $example = array_map(fn ($c) => $c[1], self::COLUMNS);
        if ($buildingCode) {
            $example['building_code'] = $buildingCode;
        }

        return (new XlsxWriter)->table('Assets', array_keys(self::COLUMNS), [array_values($example)]);
    }

    public function export(User $user): string
    {
        $rows = [];
        $assets = Asset::query()->visibleTo($user)
            ->with(['building:id,code', 'vendor:id,name', 'purchaseOrder:id,po_no', 'staff:id,code'])
            ->orderBy('building_id')->orderBy('name')->orderBy('id')->get();

        foreach ($assets as $asset) {
            $rows[] = [
                $asset->building?->code,
                $asset->department,
                $asset->category,
                $asset->code,
                $asset->brand,
                $asset->model,
                $asset->serial_no,
                $asset->specification ?: $asset->location,
                $asset->installed_on?->toDateString(),
                $asset->purchase_price,
                $asset->purchaseOrder?->po_no,
                $asset->warranty_until?->toDateString(),
                $asset->vendor?->name,
                $asset->staff?->code,
                $asset->status,
                $asset->notes,
            ];
        }

        if ($rows === []) {
            return $this->template();
        }

        return (new XlsxWriter)->table('Assets', array_keys(self::COLUMNS), $rows);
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
        $buildings = Building::query()->visibleTo($user)->get(['id', 'code'])->keyBy(fn ($b) => strtolower($b->code));
        $departments = $this->master->codes(MasterItem::TYPE_ASSET_DEPARTMENT);
        $categories = $this->master->codes(MasterItem::TYPE_ASSET_CATEGORY);
        $vendors = Vendor::query()->where('is_active', true)->get(['id', 'name']);
        $staff = Staff::query()->visibleTo($user)->where('is_active', true)->get(['id', 'code']);
        $orders = PurchaseOrder::query()->visibleTo($user)->get(['id', 'po_no', 'status']);
        $seen = [];
        $out = [];

        foreach ($rows as $row) {
            $v = $row['values'];
            $errors = [];
            $building = $buildings->get(strtolower(trim($v['building_code'] ?? '')));
            if (! $building) {
                $errors[] = 'Building code was not found.';
            }

            $department = trim($v['department'] ?? '');
            if ($department === '' || ! in_array($department, $departments, true)) {
                $errors[] = 'Department must be one of the asset departments.';
            }
            $category = trim($v['category'] ?? '');
            if ($category === '' || ! in_array($category, $categories, true)) {
                $errors[] = 'Type must be one of the asset types.';
            }

            $status = trim($v['status'] ?? '') ?: 'active';
            if (! in_array($status, Asset::STATUSES, true)) {
                $errors[] = 'Status must be active, under_repair or retired.';
            }

            $price = trim($v['purchase_price'] ?? '');
            if ($price !== '' && (! is_numeric($price) || (float) $price < 0)) {
                $errors[] = 'Purchase price must be a number.';
            }

            foreach (self::DATES as $column) {
                $date = trim($v[$column] ?? '');
                if ($date !== '' && ! $this->validDate($date)) {
                    $errors[] = ucfirst(str_replace('_', ' ', $column)).' must be a date.';
                }
            }
            $purchased = trim($v['purchase_date'] ?? '');
            $warranty = trim($v['warranty_until'] ?? '');
            if ($purchased !== '' && $warranty !== '' && $this->validDate($purchased) && $this->validDate($warranty) && $warranty < $purchased) {
                $errors[] = 'Warranty until cannot be before the purchase date.';
            }

            $vendorId = null;
            $vendorName = trim($v['vendor'] ?? '');
            if ($vendorName !== '') {
                $vendor = $vendors->first(fn ($item) => strcasecmp($item->name, $vendorName) === 0);
                if (! $vendor) {
                    $errors[] = "Vendor {$vendorName} was not found.";
                } else {
                    $vendorId = $vendor->id;
                }
            }

            $staffId = null;
            $staffCode = trim($v['staff_id'] ?? '');
            if ($staffCode !== '') {
                $member = $staff->first(fn ($item) => strcasecmp($item->code, $staffCode) === 0);
                if (! $member) {
                    $errors[] = "Staff ID {$staffCode} was not found.";
                } else {
                    $staffId = $member->id;
                }
            }

            $orderId = null;
            $poNo = trim($v['purchase_requisition'] ?? '');
            if ($poNo !== '') {
                $order = $orders->first(fn ($item) => strcasecmp($item->po_no, $poNo) === 0);
                if (! $order || $order->status !== 'approved') {
                    $errors[] = "Purchase requisition {$poNo} is not an approved requisition.";
                } else {
                    $orderId = $order->id;
                }
            }

            $code = trim($v['code'] ?? '');
            if ($building && $code !== '') {
                $key = $building->id.'|'.strtolower($code);
                if (isset($seen[$key])) {
                    $errors[] = "Code {$code} is repeated in the file (line {$seen[$key]}).";
                }
                $seen[$key] ??= $row['line'];
                if (Asset::query()->where('building_id', $building->id)->where('code', $code)->exists()) {
                    $errors[] = "Asset {$code} already exists in {$building->code}.";
                }
            } elseif ($building && $this->sameAssetExists($building->id, $department, $category, $v)) {
                $errors[] = 'This asset is already on the register.';
            }

            $out[] = [
                'line' => $row['line'],
                'data' => [
                    'building_id' => $building?->id,
                    'building_code' => $building?->code ?? ($v['building_code'] ?? ''),
                    'department' => $department,
                    'category' => $category,
                    'code' => $code !== '' ? $code : null,
                    'brand' => $this->nullable($v['brand'] ?? ''),
                    'model' => $this->nullable($v['model'] ?? ''),
                    'serial_no' => $this->nullable($v['serial_no'] ?? ''),
                    'specification' => $this->nullable($v['specification'] ?? ''),
                    'installed_on' => $this->nullable($purchased),
                    'purchase_price' => $price !== '' ? $price : null,
                    'purchase_order_id' => $orderId,
                    'warranty_until' => $this->nullable($warranty),
                    'vendor_id' => $vendorId,
                    'vendor' => $vendorName,
                    'staff_id' => $staffId,
                    'staff_code' => $staffCode,
                    'status' => $status,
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
        $item = MasterItem::query()->ofType(MasterItem::TYPE_ASSET_DEPARTMENT)->where('code', $data['department'])->first();
        Asset::create([
            'building_id' => $data['building_id'],
            'department' => $data['department'],
            'category' => $data['category'],
            'name' => $item?->name ?: $data['department'],
            'code' => $data['code'],
            'brand' => $data['brand'],
            'model' => $data['model'],
            'serial_no' => $data['serial_no'],
            'specification' => $data['specification'],
            'installed_on' => $data['installed_on'],
            'purchase_price' => $data['purchase_price'],
            'purchase_order_id' => $data['purchase_order_id'],
            'warranty_until' => $data['warranty_until'],
            'vendor_id' => $data['vendor_id'],
            'staff_id' => $data['staff_id'],
            'status' => $data['status'],
            'notes' => $data['notes'],
        ]);
    }

    /** @param  array<string, string>  $values */
    private function sameAssetExists(int $buildingId, string $department, string $category, array $values): bool
    {
        return Asset::query()->where('building_id', $buildingId)
            ->where('department', $department)
            ->where('category', $category)
            ->where('serial_no', $this->nullable($values['serial_no'] ?? ''))
            ->where('brand', $this->nullable($values['brand'] ?? ''))
            ->where('model', $this->nullable($values['model'] ?? ''))
            ->whereNull('code')
            ->exists();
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
