<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Item;
use Modules\Core\Models\Land;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Property;
use Modules\Core\Models\Staff;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\Vehicle;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorContract;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Unit;

/** Read / write shared master lists that feed form dropdowns. */
class MasterDataService
{
    /** @return list<string> */
    public function codes(string $type): array
    {
        $codes = MasterItem::query()->ofType($type)->active()->orderBy('sort_order')->orderBy('name')->pluck('code')->all();

        return $codes !== [] ? $codes : $this->fallbackCodes($type);
    }

    /**
     * @return list<array{code: string, name: string, name_bn: ?string, label: string}>
     */
    public function options(string $type): array
    {
        $rows = MasterItem::query()->ofType($type)->active()->orderBy('sort_order')->orderBy('name')->get();

        if ($rows->isEmpty()) {
            return array_map(fn (string $code) => [
                'code' => $code,
                'name' => $code,
                'name_bn' => null,
                'label' => $code,
            ], $this->fallbackCodes($type));
        }

        return $rows->map(fn (MasterItem $i) => [
            'code' => $i->code,
            'name' => $i->name,
            'name_bn' => $i->name_bn,
            'label' => $i->label(),
        ])->all();
    }

    /** @param  array{code: string, name: string, name_bn?: ?string, sort_order?: int}  $data */
    public function create(string $type, array $data): MasterItem
    {
        $this->assertType($type);
        $code = $this->normalizeCode($data['code']);

        if (MasterItem::query()->ofType($type)->where('code', $code)->exists()) {
            throw ValidationException::withMessages(['code' => 'This code is already used.']);
        }

        return MasterItem::create([
            'type' => $type,
            'code' => $code,
            'name' => trim($data['name']),
            'name_bn' => isset($data['name_bn']) && trim((string) $data['name_bn']) !== '' ? trim($data['name_bn']) : null,
            'sort_order' => (int) ($data['sort_order'] ?? 100),
            'is_active' => true,
            'is_system' => false,
        ]);
    }

    /** @param  array{name: string, name_bn?: ?string, is_active: bool, sort_order?: int}  $data */
    public function update(MasterItem $item, array $data): MasterItem
    {
        $item->update([
            'name' => trim($data['name']),
            'name_bn' => isset($data['name_bn']) && trim((string) $data['name_bn']) !== '' ? trim($data['name_bn']) : null,
            'is_active' => (bool) $data['is_active'],
            'sort_order' => (int) ($data['sort_order'] ?? $item->sort_order),
        ]);

        return $item->refresh();
    }

    public function delete(MasterItem $item): void
    {
        if ($item->is_system) {
            throw ValidationException::withMessages(['code' => 'System items cannot be deleted. Switch them off instead.']);
        }

        $item->delete();
    }

    /** Seed defaults once (safe to call repeatedly). */
    public function seedDefaults(): void
    {
        DB::transaction(function () {
            foreach ($this->defaults() as $type => $items) {
                foreach ($items as $i => $row) {
                    MasterItem::query()->firstOrCreate(
                        ['type' => $type, 'code' => $row['code']],
                        [
                            'name' => $row['name'],
                            'name_bn' => $row['name_bn'] ?? null,
                            'sort_order' => $i + 1,
                            'is_active' => true,
                            'is_system' => true,
                        ],
                    );
                }
            }
        });
    }

    /** @return array<string, list<array{code: string, name: string, name_bn?: string}>> */
    private function defaults(): array
    {
        return [
            MasterItem::TYPE_PROPERTY_CATEGORY => [
                ['code' => 'building', 'name' => 'Building', 'name_bn' => 'ভবন'],
                ['code' => 'land', 'name' => 'Land', 'name_bn' => 'জমি'],
                ['code' => 'vehicle', 'name' => 'Vehicle', 'name_bn' => 'যানবাহন'],
                ['code' => 'other', 'name' => 'Other', 'name_bn' => 'অন্যান্য'],
            ],
            MasterItem::TYPE_DOCUMENT_CATEGORY => [
                ['code' => 'deed', 'name' => 'Deed / ownership', 'name_bn' => 'দলিল / মালিকানা'],
                ['code' => 'property', 'name' => 'Property paper', 'name_bn' => 'সম্পত্তির কাগজ'],
                ['code' => 'tax_receipt', 'name' => 'Tax receipt', 'name_bn' => 'কর রসিদ'],
                ['code' => 'insurance', 'name' => 'Insurance', 'name_bn' => 'বিমা'],
                ['code' => 'licence', 'name' => 'Licence / permit', 'name_bn' => 'লাইসেন্স / অনুমতি'],
                ['code' => 'government', 'name' => 'Government document', 'name_bn' => 'সরকারি নথি'],
                ['code' => 'fire_safety', 'name' => 'Fire safety', 'name_bn' => 'অগ্নি নিরাপত্তা'],
                ['code' => 'lift_certificate', 'name' => 'Lift certificate', 'name_bn' => 'লিফট সার্টিফিকেট'],
                ['code' => 'amc', 'name' => 'AMC', 'name_bn' => 'এএমসি'],
                ['code' => 'noc', 'name' => 'NOC / clearance', 'name_bn' => 'এনওসি / ছাড়পত্র'],
                ['code' => 'utility', 'name' => 'Utility connection', 'name_bn' => 'ইউটিলিটি সংযোগ'],
                ['code' => 'agreement', 'name' => 'Agreement', 'name_bn' => 'চুক্তি'],
                ['code' => 'tenant_agreement', 'name' => 'Tenant agreement', 'name_bn' => 'ভাড়াটিয়ার চুক্তি'],
                ['code' => 'loan', 'name' => 'Loan / bank', 'name_bn' => 'ঋণ / ব্যাংক'],
                ['code' => 'drawing', 'name' => 'Drawing / design', 'name_bn' => 'নকশা / ড্রয়িং'],
                ['code' => 'other', 'name' => 'Other', 'name_bn' => 'অন্যান্য'],
            ],
            MasterItem::TYPE_INCOME_SOURCE => [
                ['code' => 'parking', 'name' => 'Parking', 'name_bn' => 'পার্কিং'],
                ['code' => 'billboard', 'name' => 'Billboard', 'name_bn' => 'বিলবোর্ড'],
                ['code' => 'tower', 'name' => 'Tower / antenna', 'name_bn' => 'টাওয়ার / অ্যান্টেনা'],
                ['code' => 'hall', 'name' => 'Hall hire', 'name_bn' => 'হল ভাড়া'],
                ['code' => 'vending', 'name' => 'Vending', 'name_bn' => 'ভেন্ডিং'],
                ['code' => 'interest', 'name' => 'Interest', 'name_bn' => 'সুদ'],
                ['code' => 'other', 'name' => 'Other', 'name_bn' => 'অন্যান্য'],
            ],
            MasterItem::TYPE_BUILDING_TYPE => $this->labeledRows([
                ['residential', 'Residential', 'আবাসিক'],
                ['commercial', 'Commercial', 'বাণিজ্যিক'],
                ['mixed', 'Mixed', 'মিশ্র'],
            ]),
            MasterItem::TYPE_PROPERTY_OWNERSHIP => $this->labeledRows([
                ['own', 'Own', 'নিজস্ব'],
                ['partnership', 'Partnership', 'অংশীদারিত্ব'],
                ['managed', 'Managed', 'পরিচালিত'],
            ]),
            MasterItem::TYPE_PROPERTY_LIFECYCLE => $this->labeledRows([
                ['under_construction', 'Under construction', 'নির্মাণাধীন'],
                ['operational', 'Operational', 'চালু'],
                ['archived', 'Archived', 'সংরক্ষিত'],
            ]),
            MasterItem::TYPE_LAND_UNIT => $this->labeledRows([
                ['katha', 'Katha', 'কাঠা'],
                ['decimal', 'Decimal', 'ডেসিমল'],
                ['sqft', 'Sq.ft', 'বর্গফুট'],
                ['bigha', 'Bigha', 'বিঘা'],
                ['acre', 'Acre', 'একর'],
            ]),
            MasterItem::TYPE_VEHICLE_FUEL => $this->labeledRows([
                ['petrol', 'Petrol', 'পেট্রোল'],
                ['diesel', 'Diesel', 'ডিজেল'],
                ['cng', 'CNG', 'সিএনজি'],
                ['electric', 'Electric', 'ইলেকট্রিক'],
                ['hybrid', 'Hybrid', 'হাইব্রিড'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_EXPENSE_PAYMENT_METHOD => $this->labeledRows([
                ['cash', 'Cash', 'নগদ'],
                ['bkash', 'bKash', 'বিকাশ'],
                ['nagad', 'Nagad', 'নগদ (Nagad)'],
                ['bank', 'Bank', 'ব্যাংক'],
                ['cheque', 'Cheque', 'চেক'],
                ['petty_cash', 'Petty cash', 'পেটি ক্যাশ'],
            ]),
            MasterItem::TYPE_RENT_PAYMENT_METHOD => $this->labeledRows([
                ['cash', 'Cash', 'নগদ'],
                ['bkash', 'bKash', 'বিকাশ'],
                ['nagad', 'Nagad', 'নগদ (Nagad)'],
                ['rocket', 'Rocket', 'রকেট'],
                ['bank', 'Bank transfer', 'ব্যাংক'],
                ['cheque', 'Cheque', 'চেক'],
                ['card', 'Card', 'কার্ড'],
                ['online', 'Online', 'অনলাইন'],
            ]),
            MasterItem::TYPE_VENDOR_TYPE => $this->labeledRows([
                ['supplier', 'Supplier', 'সরবরাহকারী'],
                ['contractor', 'Contractor', 'ঠিকাদার'],
                ['service', 'Service provider', 'সেবা প্রদানকারী'],
                ['amc', 'AMC', 'এএমসি'],
                ['consultant', 'Consultant', 'পরামর্শদাতা'],
                ['broker', 'Broker', 'দালাল'],
                ['lawyer', 'Lawyer', 'আইনজীবী'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_STAFF_DEPARTMENT => $this->labeledRows([
                ['administration', 'Administration', 'প্রশাসন'],
                ['accounts', 'Accounts', 'হিসাব'],
                ['security', 'Security', 'নিরাপত্তা'],
                ['housekeeping', 'Housekeeping', 'হাউসকিপিং'],
                ['maintenance', 'Maintenance', 'রক্ষণাবেক্ষণ'],
                ['operations', 'Operations', 'পরিচালনা'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_STAFF_DESIGNATION => $this->labeledRows([
                ['caretaker', 'Caretaker', 'কেয়ারটেকার'],
                ['guard', 'Guard', 'গার্ড'],
                ['cleaner', 'Cleaner', 'ক্লিনার'],
                ['lift_operator', 'Lift operator', 'লিফট অপারেটর'],
                ['electrician', 'Electrician', 'ইলেকট্রিশিয়ান'],
                ['plumber', 'Plumber', 'প্লাম্বার'],
                ['driver', 'Driver', 'ড্রাইভার'],
                ['manager', 'Manager', 'ম্যানেজার'],
                ['accountant', 'Accountant', 'হিসাবরক্ষক'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_STAFF_SALARY_TYPE => $this->labeledRows([
                ['monthly', 'Monthly salary', 'মাসিক বেতন'],
                ['daily', 'Daily wage', 'দৈনিক মজুরি'],
            ]),
            MasterItem::TYPE_COMPLAINT_CATEGORY => $this->labeledRows([
                ['plumbing', 'Plumbing', 'প্লাম্বিং'],
                ['electrical', 'Electrical', 'বৈদ্যুতিক'],
                ['lift', 'Lift', 'লিফট'],
                ['gas', 'Gas', 'গ্যাস'],
                ['water', 'Water supply', 'পানি'],
                ['cleaning', 'Cleaning', 'পরিচ্ছন্নতা'],
                ['security', 'Security', 'নিরাপত্তা'],
                ['civil', 'Civil / structure', 'নির্মাণ / কাঠামো'],
                ['noise', 'Noise / neighbours', 'শব্দ / প্রতিবেশী'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_COMPLAINT_PRIORITY => $this->labeledRows([
                ['low', 'Low', 'নিম্ন'],
                ['normal', 'Normal', 'সাধারণ'],
                ['high', 'High', 'উচ্চ'],
                ['urgent', 'Urgent', 'জরুরি'],
            ]),
            MasterItem::TYPE_UNIT_TYPE => $this->labeledRows([
                ['flat', 'Flat', 'ফ্ল্যাট'],
                ['shop', 'Shop', 'দোকান'],
                ['office', 'Office', 'অফিস'],
                ['parking', 'Parking', 'পার্কিং'],
                ['godown', 'Godown', 'গোডাউন'],
                ['rooftop', 'Rooftop', 'ছাদ'],
            ]),
            MasterItem::TYPE_UNIT_CATEGORY => $this->labeledRows([
                ['residential', 'Residential', 'আবাসিক'],
                ['commercial', 'Commercial', 'বাণিজ্যিক'],
                ['mixed', 'Mixed', 'মিশ্র'],
            ]),
            MasterItem::TYPE_METER_TYPE => $this->labeledRows([
                ['electricity', 'Electricity', 'বিদ্যুৎ'],
                ['gas', 'Gas', 'গ্যাস'],
                ['water', 'Water', 'পানি'],
            ]),
            MasterItem::TYPE_ASSET_CATEGORY => $this->labeledRows([
                ['lift', 'Lift', 'লিফট'],
                ['generator', 'Generator / IPS', 'জেনারেটর / আইপিএস'],
                ['pump', 'Water pump', 'পানির পাম্প'],
                ['tank', 'Water tank', 'পানির ট্যাংক'],
                ['ac', 'Air conditioner', 'এয়ার কন্ডিশনার'],
                ['fire', 'Fire safety', 'ফায়ার সেফটি'],
                ['cctv', 'CCTV / Security', 'সিসিটিভি / নিরাপত্তা'],
                ['electrical', 'Electrical', 'বৈদ্যুতিক'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_ASSET_DEPARTMENT => $this->labeledRows([
                ['electrical', 'Electrical', 'বৈদ্যুতিক'],
                ['plumbing', 'Plumbing', 'প্লাম্বিং'],
                ['security', 'Security', 'নিরাপত্তা'],
                ['lift', 'Lift', 'লিফট'],
                ['generator', 'Generator', 'জেনারেটর'],
                ['civil', 'Civil', 'সিভিল'],
                ['admin', 'Admin', 'প্রশাসন'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
            MasterItem::TYPE_INVENTORY_UNIT => $this->labeledRows([
                ['pcs', 'Pieces', 'পিস'],
                ['kg', 'Kilogram', 'কেজি'],
                ['g', 'Gram', 'গ্রাম'],
                ['ltr', 'Litre', 'লিটার'],
                ['ml', 'Millilitre', 'মিলিলিটার'],
                ['box', 'Box', 'বক্স'],
                ['bag', 'Bag', 'ব্যাগ'],
                ['set', 'Set', 'সেট'],
                ['pair', 'Pair', 'জোড়া'],
                ['roll', 'Roll', 'রোল'],
                ['m', 'Metre', 'মিটার'],
                ['ft', 'Foot', 'ফুট'],
                ['sft', 'Sq.ft', 'বর্গফুট'],
                ['cft', 'Cu.ft', 'ঘনফুট'],
                ['ton', 'Ton', 'টন'],
                ['bottle', 'Bottle', 'বোতল'],
                ['pack', 'Pack', 'প্যাক'],
            ]),
            MasterItem::TYPE_VENDOR_CONTRACT_TYPE => $this->labeledRows([
                ['amc', 'AMC', 'এএমসি'],
                ['service', 'Service', 'সার্ভিস'],
                ['supply', 'Supply', 'সরবরাহ'],
                ['insurance', 'Insurance', 'বিমা'],
                ['license', 'Licence / permit', 'লাইসেন্স / অনুমতি'],
                ['lease', 'Lease / rent', 'ইজারা / ভাড়া'],
                ['other', 'Other', 'অন্যান্য'],
            ]),
        ];
    }

    /** @param list<array{0: string, 1: string, 2: string}> $rows
     * @return list<array{code: string, name: string, name_bn: string}>
     */
    private function labeledRows(array $rows): array
    {
        return array_map(fn (array $r) => ['code' => $r[0], 'name' => $r[1], 'name_bn' => $r[2]], $rows);
    }

    /** @return list<string> */
    private function fallbackCodes(string $type): array
    {
        return match ($type) {
            MasterItem::TYPE_PROPERTY_CATEGORY => Property::KINDS,
            MasterItem::TYPE_DOCUMENT_CATEGORY => VaultDocument::CATEGORIES,
            MasterItem::TYPE_INCOME_SOURCE => OtherIncome::SOURCES,
            MasterItem::TYPE_BUILDING_TYPE => ['residential', 'commercial', 'mixed'],
            MasterItem::TYPE_PROPERTY_OWNERSHIP => Property::OWNERSHIP,
            MasterItem::TYPE_PROPERTY_LIFECYCLE => Property::LIFECYCLE,
            MasterItem::TYPE_LAND_UNIT => Land::UNITS,
            MasterItem::TYPE_VEHICLE_FUEL => Vehicle::FUELS,
            MasterItem::TYPE_EXPENSE_PAYMENT_METHOD => Expense::METHODS,
            MasterItem::TYPE_RENT_PAYMENT_METHOD => Payment::METHODS,
            MasterItem::TYPE_VENDOR_TYPE => Vendor::TYPES,
            MasterItem::TYPE_STAFF_DESIGNATION => Staff::DESIGNATIONS,
            MasterItem::TYPE_STAFF_DEPARTMENT => Staff::DEPARTMENTS,
            MasterItem::TYPE_STAFF_SALARY_TYPE => Staff::SALARY_TYPES,
            MasterItem::TYPE_COMPLAINT_CATEGORY => Complaint::CATEGORIES,
            MasterItem::TYPE_COMPLAINT_PRIORITY => Complaint::PRIORITIES,
            MasterItem::TYPE_UNIT_TYPE => Unit::TYPES,
            MasterItem::TYPE_UNIT_CATEGORY => Unit::CATEGORIES,
            MasterItem::TYPE_METER_TYPE => Meter::TYPES,
            MasterItem::TYPE_ASSET_CATEGORY => Asset::CATEGORIES,
            MasterItem::TYPE_ASSET_DEPARTMENT => Asset::DEPARTMENTS,
            MasterItem::TYPE_INVENTORY_UNIT => Item::UNITS,
            MasterItem::TYPE_VENDOR_CONTRACT_TYPE => VendorContract::TYPES,
            default => [],
        };
    }

    private function assertType(string $type): void
    {
        if (! in_array($type, MasterItem::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Unknown master data type.']);
        }
    }

    private function normalizeCode(string $code): string
    {
        $code = strtolower(trim($code));
        $code = preg_replace('/[^a-z0-9_]+/', '_', $code) ?? '';
        $code = trim($code, '_');

        if ($code === '' || strlen($code) > 60) {
            throw ValidationException::withMessages(['code' => 'Use a short code with letters, numbers and underscores.']);
        }

        return $code;
    }
}
