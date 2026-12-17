<?php

/** Texts of the SMS that go to tenants. Keep them short: one SMS is about 160 characters (70 in Bangla). */
return [
    'bill_issued' => 'Dear :name, your bill :bill_no for :month (:place) is Tk :amount. Due date: :due.',
    'payment_received' => 'Dear :name, we received Tk :amount on :date (receipt :receipt). Thank you.:balance',
    'payment_balance' => ' Balance due: Tk :balance.',
    'bill_due_soon' => 'Reminder: bill :bill_no, Tk :balance, is due on :due. Please pay in time.',
    'bill_overdue' => 'Dear :name, bill :bill_no (Tk :balance) was due on :due. Please pay as soon as possible.',
    'escalation_tasks_overdue' => ':building: :count checklist task(s) still not done, the oldest from :days day(s) ago or more.',
    'escalation_bills_overdue' => ':building: :count bill(s), Tk :amount, are overdue by :days days or more.',
    'escalation_complaints_stale' => ':building: :count complaint(s) are still open after :days days.',
    // WhatsApp (typed by a person, so they can be longer than an SMS)
    'wa_hello' => 'Dear :name,',
    'wa_bill_due' => 'Dear :name, your bill :bill_no for :month (:place): total Tk :total, paid Tk :paid, balance Tk :balance. Due date: :due. Please pay in time. Thank you. - :sender',
    'wa_bill_paid' => 'Dear :name, your bill :bill_no for :month (:place) of Tk :total is fully paid. Thank you. - :sender',
    'wa_due' => 'Dear :name, your unpaid balance for :place is Tk :total (:count bill(s), the oldest due on :oldest). Please pay as soon as you can. Thank you. - :sender',
    'escalation_budget_over' => ':building: :count cost line(s) went over the :month budget by Tk :amount, :percent% or more over on the worst ones.',
    'escalation_payables_overdue' => ':building: :count supplier bill(s), Tk :amount, are overdue by :days days or more.',
    'escalation_vault_expiry' => ':building: :count document(s) in the vault have expired.',
    'head_office' => 'Head office',
    'otp' => 'Your login code is :code. It is valid for :minutes minutes. Do not share it.',
];
