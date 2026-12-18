<?php

/*
|--------------------------------------------------------------------------
| CPMS - Module configuration
|--------------------------------------------------------------------------
| One application, one database, two business modules on top of a shared Core.
|
|   core         -> always on  (users, roles, buildings master, vendors, expense ...)
|   rental       -> Module A   (Rental & Property Operations)
|   construction -> Module B   (Construction Management)
|
| Turn a module on/off from .env:  MODULE_RENTAL=true  MODULE_CONSTRUCTION=false
*/

return [

    'modules' => [
        'rental' => env('MODULE_RENTAL', true),
        'construction' => env('MODULE_CONSTRUCTION', false),
    ],

    // Roles seeded by CoreDatabaseSeeder. 'owner' bypasses every permission check.
    'owner_role' => 'owner',

    // Expenses up to this amount are approved automatically; bigger ones wait for someone with
    // the core.expenses.approve permission. Users who can approve are never held back.
    'expense_approval_limit' => (float) env('EXPENSE_APPROVAL_LIMIT', 5000),

    // Purchase requisitions: multi-level chain. Amounts at or below this skip the chain only when
    // the requester may already approve at management level (or is owner).
    'po_approval_limit' => (float) env('PO_APPROVAL_LIMIT', 20000),

    // Inventory purchase requisition approval chain (in order).
    'requisition_approval_levels' => [
        ['key' => 'department', 'permission' => 'core.requisitions.dept'],
        ['key' => 'admin', 'permission' => 'core.requisitions.admin'],
        ['key' => 'management', 'permission' => 'core.requisitions.mgmt'],
    ],

    // Document vault: renewals, fees, and how far ahead staff are warned.
    'documents' => [
        'warn_days' => (int) env('DOCUMENTS_WARN_DAYS', 30),           // at least 1 month before update/expiry
        'weekly_reminders' => (bool) env('DOCUMENTS_WEEKLY_REMINDERS', true), // one alert per ISO week while in the window
    ],

    // What happens when things are left undone (job: rental:escalate, daily 18:00).
    'escalation' => [
        'enabled' => (bool) env('ESCALATION_ENABLED', true),
        'sms' => (bool) env('ESCALATION_SMS', true),             // text the owner / GM for the critical ones (only when SMS_ENABLED)
        'task_critical_days' => (int) env('ESCALATION_TASK_DAYS', 1),            // a task still pending this many days after its date
        'bill_critical_days' => (int) env('ESCALATION_BILL_DAYS', 30),          // a bill overdue this many days
        'complaint_warn_days' => (int) env('ESCALATION_COMPLAINT_WARN_DAYS', 3), // an active complaint older than this
        'complaint_critical_days' => (int) env('ESCALATION_COMPLAINT_DAYS', 7),
        'budget_critical_percent' => (int) env('ESCALATION_BUDGET_PERCENT', 20),   // a cost line this far over its monthly budget goes to the owner too
        'payable_critical_days' => (int) env('ESCALATION_PAYABLE_DAYS', 15),     // a supplier bill unpaid this many days after its due date
    ],

    // Double-entry books (chart of accounts, journal). When off, nothing is posted and the pages still show what is there.
    'ledger' => [
        'enabled' => (bool) env('LEDGER_ENABLED', true),
    ],

    // The tax summary report. These are settings of the report, not tax advice: check the rates with your accountant.
    'tax' => [
        'fiscal_year_start_month' => (int) env('TAX_FISCAL_YEAR_START_MONTH', 7),   // Bangladesh: July to June
        'vat_percent' => (float) env('TAX_VAT_PERCENT', 15),                        // 0 = no VAT column
        'vat_inclusive' => (bool) env('TAX_VAT_INCLUSIVE', false),                  // true when the rent already contains the VAT
        'vat_categories' => ['commercial'],                                         // unit categories the VAT is worked out for (residential, commercial, mixed)
        'holding_tax_category' => env('TAX_HOLDING_CATEGORY', 'Government / Tax'),  // the expense category the holding tax is paid under
    ],

    // Self check-in of staff from their phone.
    'attendance' => [
        'late_after' => env('ATTENDANCE_LATE_AFTER', '10:00'),   // checking in after this time (HH:MM) counts as "late"
        'selfie_required' => (bool) env('ATTENDANCE_SELFIE_REQUIRED', true),
    ],

    // Text messages to tenants. Off by default; with driver "log" nothing leaves the server (see storage/logs).
    'sms' => [
        'enabled' => (bool) env('SMS_ENABLED', false),
        'driver' => env('SMS_DRIVER', 'log'),          // log | http
        'country_code' => '880',
        'locale' => env('SMS_LOCALE', 'bn'),            // language of the automatic texts
        'remind_days_before' => (int) env('SMS_REMIND_DAYS_BEFORE', 3),
        'overdue_repeat_days' => (int) env('SMS_OVERDUE_REPEAT_DAYS', 7),
        'overdue_max' => (int) env('SMS_OVERDUE_MAX', 4),
        'http' => [
            'url' => env('SMS_HTTP_URL'),
            'api_key' => env('SMS_HTTP_KEY'),
            'sender' => env('SMS_HTTP_SENDER'),
            // names of the form fields this provider expects
            'fields' => [
                'api_key' => env('SMS_HTTP_FIELD_KEY', 'api_key'),
                'sender' => env('SMS_HTTP_FIELD_SENDER', 'senderid'),
                'to' => env('SMS_HTTP_FIELD_TO', 'number'),
                'message' => env('SMS_HTTP_FIELD_MESSAGE', 'message'),
            ],
        ],
    ],

    // Tenant portal (/portal): tenants log in with their phone number and a code sent by SMS.
    'portal' => [
        'enabled' => (bool) env('PORTAL_ENABLED', true),
        'otp_minutes' => 10,          // how long a code stays valid
        'otp_max_attempts' => 5,      // wrong guesses before the code is dead
        'otp_resend_seconds' => 60,   // wait between two codes for the same number
        'otp_per_hour' => 5,          // codes per number per hour
        // Online pay: redirect unpaid bills to a third-party checkout URL (demo by default).
        // Change PORTAL_PAYMENT_URL in .env when you plug in the real gateway.
        'payment_enabled' => (bool) env('PORTAL_PAYMENT_ENABLED', true),
        'payment_url' => env('PORTAL_PAYMENT_URL', 'https://sandbox.sslcommerz.com/EasyCheckOut/testcline'),
        // When true, a valid signed return from checkout books the rent receipt (demo / sandbox).
        // Turn off for live gateways that settle only via webhook.
        'payment_auto_settle' => (bool) env('PORTAL_PAYMENT_AUTO_SETTLE', true),
    ],

    // Hours within which a maintenance ticket should be finished, by priority (SLA).
    'complaint_sla_hours' => [
        'urgent' => 4,
        'high' => 24,
        'normal' => 72,
        'low' => 168,
    ],

    // Main meter vs sub-meters: a difference above this share (%) of the main meter is worth a look.
    'utility_loss_pct' => (float) env('UTILITY_LOSS_PCT', 15),

    // Construction: which expense category carries each kind of BOQ cost, and when a budget line raises an alert.
    'construction' => [
        'cost_heads' => [
            'material' => 'Construction Material',
            'labour' => 'Labour',
            'contractor' => 'Contractor / Work Order',
            'equipment' => 'Equipment & Rental',
            'overhead' => 'Site Overhead',
        ],
        'contingency_category' => 'Contingency',
        // proposed on a new work order (the person may change them)
        'default_retention_percent' => (float) env('CONS_RETENTION_PERCENT', 5),
        'default_tax_percent' => (float) env('CONS_TAX_PERCENT', 0),
        'budget_warn_percent' => (float) env('CONS_BUDGET_WARN_PERCENT', 80),
        'dlp_months' => (int) env('CONS_DLP_MONTHS', 12),
        // Equipment settle: BDT per litre when the form leaves fuel rate blank.
        'default_fuel_rate' => (float) env('CONS_FUEL_RATE', 130),
    ],

    // Supported UI languages (code => label)
    'locales' => [
        'bn' => 'বাংলা',
        'en' => 'English',
    ],
];
