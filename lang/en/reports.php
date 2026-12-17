<?php

return [
    'total' => 'Total',
    'period' => 'Period: :from to :to',
    'head_office' => 'Head office',
    'no_vendor' => '(no vendor)',

    'expenses' => ['title' => 'Expense report', 'desc' => 'Approved expenses of the period by category, building, vendor or month.'],
    'building_profit' => ['title' => 'Profit by building', 'desc' => 'Income, costs and result of every building, from the books.', 'note' => 'From the books: rent counts when billed, costs when approved.'],
    'budget_actual' => ['title' => 'Budget vs actual', 'desc' => 'Planned cost of the months in the period against what was spent.'],
    'cheques' => ['title' => 'Cheque register', 'desc' => 'Cheques received and issued, by the date written on them.', 'note' => 'The total leaves out cancelled and bounced cheques.'],
    'collection' => ['title' => 'Rent collection', 'desc' => 'Rent billed for the months of the period against what has been paid on those bills.', 'note' => 'Billed / collected / outstanding are for the bills of those months. "Receipts" are all money received in the period.'],
    'aging' => ['title' => 'Overdue rent (aging)', 'desc' => 'Unpaid rent tenant by tenant, by how long it is overdue.', 'note' => 'Balances as they are today (:date). "Current" is not yet due.'],
    'deposits' => ['title' => 'Security deposits held', 'desc' => 'The deposits we still hold for tenants, lease by lease.', 'note' => 'Only leases with a deposit still held are listed.'],
    'occupancy' => ['title' => 'Occupancy and vacancy', 'desc' => 'Let, empty and other units per building, and the monthly rent the empty ones could bring.', 'note' => 'Occupancy = occupied / units that can be let (owner-used units are left out). "Other" = reserved, under maintenance, owner-used.'],
    'lease_expiry' => ['title' => 'Leases ending soon', 'desc' => 'Running leases that end in the next 30 to 180 days.', 'note' => 'Leases ending within :days days from today.'],
    'tenants' => ['title' => 'Tenant list', 'desc' => 'Who lives where now: one line per running lease.'],
    'complaints' => ['title' => 'Complaints', 'desc' => 'Complaints of the period: how many, how many are done, how long it took, repeats and cost.'],

    'tax' => [
        'title' => 'Tax summary',
        'desc' => 'Rental income, VAT on commercial rent, holding tax paid and running costs per building - for a financial year or any period.',
        'basis' => 'Rent and service charge are those billed for the months of the period (issued bills, whatever has been paid since); utilities and other pass-through charges are left out. Other income is by the date received; costs are approved operating expenses by their date.',
        'vat_exclusive' => 'VAT is worked out as :percent% on top of the rent and service charge of :categories units.',
        'vat_inclusive' => 'VAT is taken as already inside the rent and service charge of :categories units (:percent%), so it is taken out of the surplus.',
        'holding' => 'Holding tax is what was paid under the expense category ":category".',
        'surplus' => 'Surplus = gross income less holding tax and other running costs; it is before income tax. Rates and rules are settings: check them with your accountant.',
    ],
    'tax_year' => 'Financial year :years',

    'col' => [
        'service' => 'Service charge', 'other_income' => 'Other income', 'gross' => 'Gross income', 'vat_base' => 'VAT base', 'vat' => 'VAT', 'holding_tax' => 'Holding tax paid', 'costs' => 'Other running costs', 'surplus' => 'Surplus',
        'group_category' => 'Category', 'group_building' => 'Building', 'group_vendor' => 'Vendor', 'group_month' => 'Month',
        'count' => 'Entries', 'amount' => 'Amount', 'share' => 'Share',
        'building' => 'Building', 'income' => 'Income', 'expense' => 'Costs', 'net' => 'Result', 'margin' => 'Margin',
        'category' => 'Category', 'budget' => 'Budget', 'actual' => 'Spent', 'left' => 'Left', 'used' => 'Used',
        'date' => 'Date', 'direction' => 'Direction', 'cheque_no' => 'Cheque no.', 'bank' => 'Bank', 'party' => 'Party', 'status' => 'Status',
        'bills' => 'Bills', 'billed' => 'Billed', 'collected' => 'Collected', 'outstanding' => 'Outstanding', 'efficiency' => 'Collected %', 'receipts' => 'Receipts',
        'unit' => 'Unit', 'tenant' => 'Tenant', 'phone' => 'Phone', 'current' => 'Not yet due', 'd30' => '1-30 days', 'd60' => '31-60 days', 'd90' => '61-90 days', 'd90plus' => 'Over 90 days', 'total' => 'Total',
        'lease_no' => 'Lease', 'received' => 'Received', 'adjusted' => 'Adjusted', 'refunded' => 'Refunded', 'forfeited' => 'Forfeited', 'balance' => 'Held',
        'units' => 'Units', 'occupied' => 'Occupied', 'vacant' => 'Vacant', 'other' => 'Other', 'occupancy' => 'Occupancy', 'loss' => 'Rent lost / month',
        'end_date' => 'Ends on', 'days_left' => 'Days left', 'rent' => 'Rent', 'type' => 'Type', 'start_date' => 'Starts on',
        'done' => 'Done', 'open' => 'Open', 'avg_days' => 'Avg. days to fix', 'repeat' => 'Repeats', 'cost' => 'Cost',
    ],

    'direction' => ['received' => 'Received', 'issued' => 'Issued'],
    'cheque_status' => ['pending' => 'Pending', 'deposited' => 'Deposited', 'cleared' => 'Cleared', 'bounced' => 'Bounced', 'cancelled' => 'Cancelled'],
    'lease_status' => ['draft' => 'Draft', 'active' => 'Active', 'expired' => 'Expired', 'terminated' => 'Terminated', 'renewed' => 'Renewed'],
    'tenant_type' => ['family' => 'Family', 'bachelor' => 'Bachelor', 'corporate' => 'Corporate', 'business' => 'Business'],
    'complaint_category' => [
        'plumbing' => 'Plumbing', 'electrical' => 'Electrical', 'lift' => 'Lift', 'gas' => 'Gas', 'water' => 'Water', 'cleaning' => 'Cleaning',
        'security' => 'Security', 'civil' => 'Civil work', 'noise' => 'Noise', 'other' => 'Other',
    ],
];