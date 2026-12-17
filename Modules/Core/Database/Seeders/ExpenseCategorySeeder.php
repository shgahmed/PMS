<?php

namespace Modules\Core\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Models\ExpenseCategory;

/** Starter expense categories. Safe to re-run - existing rows are left alone. */
class ExpenseCategorySeeder extends Seeder
{
    /** [name, name_bn, type, module] */
    private const CATEGORIES = [
        ['Utility (Common)', 'কমন ইউটিলিটি (বিদ্যুৎ/পানি/গ্যাস)', 'operating', 'rental'],
        ['Staff & Salary', 'স্টাফ ও বেতন', 'operating', 'rental'],
        ['Maintenance - Civil', 'রক্ষণাবেক্ষণ - সিভিল', 'operating', 'rental'],
        ['Maintenance - Electrical', 'রক্ষণাবেক্ষণ - ইলেকট্রিক্যাল', 'operating', 'rental'],
        ['Maintenance - Plumbing', 'রক্ষণাবেক্ষণ - প্লাম্বিং', 'operating', 'rental'],
        ['Lift', 'লিফট', 'operating', 'rental'],
        ['Generator / IPS', 'জেনারেটর / আইপিএস', 'operating', 'rental'],
        ['Cleaning & Pest Control', 'পরিষ্কার ও পোকামাকড় দমন', 'operating', 'rental'],
        ['Security & Safety', 'নিরাপত্তা', 'operating', 'rental'],
        ['Government / Tax', 'সরকারি ফি / ট্যাক্স', 'operating', 'rental'],
        ['Legal', 'আইনি খরচ', 'operating', 'rental'],
        ['Insurance', 'বীমা', 'operating', 'rental'],
        ['Marketing / Broker', 'মার্কেটিং / ব্রোকার', 'operating', 'rental'],
        ['Office / Admin', 'অফিস / প্রশাসন', 'operating', 'head_office'],
        ['Refund (Advance)', 'অগ্রিম ফেরত', 'operating', 'rental'],
        ['Misc / Petty Cash', 'বিবিধ / পেটি ক্যাশ', 'operating', 'all'],
        ['Capital Expense (Renovation)', 'মূলধনী খরচ (সংস্কার)', 'capital', 'rental'],
        // Construction (capital) - only offered when the Construction module is switched on
        ['Land & Legal', 'জমি ও আইনি', 'capital', 'construction'],
        ['Approval & Fees', 'অনুমোদন ও ফি', 'capital', 'construction'],
        ['Design & Consultancy', 'ডিজাইন ও পরামর্শ', 'capital', 'construction'],
        ['Construction Material', 'নির্মাণ সামগ্রী', 'capital', 'construction'],
        ['Contractor / Work Order', 'ঠিকাদার / ওয়ার্ক অর্ডার', 'capital', 'construction'],
        ['Labour', 'শ্রমিক', 'capital', 'construction'],
        ['Equipment & Rental', 'যন্ত্রপাতি ও ভাড়া', 'capital', 'construction'],
        ['Utility Connection', 'ইউটিলিটি সংযোগ', 'capital', 'construction'],
        ['Site Overhead', 'সাইট ওভারহেড', 'capital', 'construction'],
        ['Interest during Construction', 'নির্মাণকালীন সুদ', 'capital', 'construction'],
        ['Contingency', 'কনটিনজেন্সি', 'capital', 'construction'],
    ];

    public function run(): void
    {
        foreach (self::CATEGORIES as [$name, $nameBn, $type, $module]) {
            ExpenseCategory::firstOrCreate(['name' => $name, 'module' => $module], ['name_bn' => $nameBn, 'type' => $type]);
        }
    }
}
