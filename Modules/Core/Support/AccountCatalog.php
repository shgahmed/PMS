<?php

namespace Modules\Core\Support;

/** The accounts the program posts to by itself. Anything else in the chart is the accountant's own. */
class AccountCatalog
{
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    /** Debit-normal types; the others grow with credits. */
    public const DEBIT_TYPES = ['asset', 'expense'];

    /** @var array<string, array{code: string, name: string, name_bn: string, type: string, group: string}> */
    public const SYSTEM = [
        'cash' => ['code' => '1010', 'name' => 'Cash in Hand', 'name_bn' => 'হাতে নগদ', 'type' => 'asset', 'group' => 'Current assets'],
        'bank' => ['code' => '1020', 'name' => 'Bank', 'name_bn' => 'ব্যাংক', 'type' => 'asset', 'group' => 'Current assets'],
        'mobile' => ['code' => '1030', 'name' => 'Mobile Banking (bKash / Nagad / Rocket)', 'name_bn' => 'মোবাইল ব্যাংকিং', 'type' => 'asset', 'group' => 'Current assets'],
        'petty' => ['code' => '1050', 'name' => 'Petty Cash', 'name_bn' => 'খুচরা নগদ', 'type' => 'asset', 'group' => 'Current assets'],
        'ar' => ['code' => '1100', 'name' => 'Rent Receivable (Tenants)', 'name_bn' => 'ভাড়াটিয়ার কাছে পাওনা', 'type' => 'asset', 'group' => 'Current assets'],
        'wip' => ['code' => '1550', 'name' => 'Construction Work in Progress', 'name_bn' => 'নির্মাণাধীন সম্পদ (WIP)', 'type' => 'asset', 'group' => 'Fixed assets'],
        'capex' => ['code' => '1600', 'name' => 'Capital Expenditure (Fixed Assets)', 'name_bn' => 'মূলধনী ব্যয় (স্থায়ী সম্পদ)', 'type' => 'asset', 'group' => 'Fixed assets'],

        'deposits' => ['code' => '2100', 'name' => 'Security Deposits Held', 'name_bn' => 'জামানত (ভাড়াটিয়ার)', 'type' => 'liability', 'group' => 'Current liabilities'],
        'advances' => ['code' => '2110', 'name' => 'Tenant Advances', 'name_bn' => 'ভাড়াটিয়ার অগ্রিম', 'type' => 'liability', 'group' => 'Current liabilities'],

        'capital' => ['code' => '3010', 'name' => "Owner's Capital", 'name_bn' => 'মালিকের মূলধন', 'type' => 'equity', 'group' => 'Equity'],
        'retained' => ['code' => '3500', 'name' => 'Retained Earnings', 'name_bn' => 'সঞ্চিত আয়', 'type' => 'equity', 'group' => 'Equity'],
        'opening' => ['code' => '3900', 'name' => 'Opening Balance Equity', 'name_bn' => 'প্রারম্ভিক ভারসাম্য', 'type' => 'equity', 'group' => 'Equity'],

        'rent' => ['code' => '4010', 'name' => 'Rent Income', 'name_bn' => 'ভাড়া আয়', 'type' => 'income', 'group' => 'Operating income'],
        'service' => ['code' => '4020', 'name' => 'Service Charge Income', 'name_bn' => 'সার্ভিস চার্জ আয়', 'type' => 'income', 'group' => 'Operating income'],
        'utility' => ['code' => '4025', 'name' => 'Utility Charges Recovered', 'name_bn' => 'ইউটিলিটি আদায়', 'type' => 'income', 'group' => 'Operating income'],
        'charges' => ['code' => '4030', 'name' => 'Other Charges Income', 'name_bn' => 'অন্যান্য চার্জ আয়', 'type' => 'income', 'group' => 'Operating income'],
        'late_fee' => ['code' => '4040', 'name' => 'Late Fee Income', 'name_bn' => 'বিলম্ব ফি আয়', 'type' => 'income', 'group' => 'Operating income'],
        'forfeit' => ['code' => '4050', 'name' => 'Forfeited Deposits & Move-out Charges', 'name_bn' => 'জামানত থেকে কর্তন', 'type' => 'income', 'group' => 'Other income'],
        'discount' => ['code' => '4090', 'name' => 'Discounts Allowed', 'name_bn' => 'ছাড় (কমিশন)', 'type' => 'income', 'group' => 'Operating income'],

        'inc_parking' => ['code' => '4110', 'name' => 'Parking Income', 'name_bn' => 'পার্কিং আয়', 'type' => 'income', 'group' => 'Other income'],
        'inc_billboard' => ['code' => '4120', 'name' => 'Billboard / Signage Income', 'name_bn' => 'বিলবোর্ড আয়', 'type' => 'income', 'group' => 'Other income'],
        'inc_tower' => ['code' => '4130', 'name' => 'Tower / Antenna Income', 'name_bn' => 'টাওয়ার আয়', 'type' => 'income', 'group' => 'Other income'],
        'inc_hall' => ['code' => '4140', 'name' => 'Hall Rent Income', 'name_bn' => 'হল ভাড়া আয়', 'type' => 'income', 'group' => 'Other income'],
        'inc_vending' => ['code' => '4150', 'name' => 'Vending Income', 'name_bn' => 'ভেন্ডিং আয়', 'type' => 'income', 'group' => 'Other income'],
        'inc_interest' => ['code' => '4160', 'name' => 'Interest Income', 'name_bn' => 'সুদ আয়', 'type' => 'income', 'group' => 'Other income'],
        'inc_other' => ['code' => '4190', 'name' => 'Miscellaneous Income', 'name_bn' => 'বিবিধ আয়', 'type' => 'income', 'group' => 'Other income'],

        'exp_misc' => ['code' => '5900', 'name' => 'Uncategorised Expense', 'name_bn' => 'শ্রেণিহীন ব্যয়', 'type' => 'expense', 'group' => 'Operating expenses'],
    ];

    public static function isDebitNormal(string $type): bool
    {
        return in_array($type, self::DEBIT_TYPES, true);
    }
}
