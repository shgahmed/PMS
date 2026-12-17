<?php

/** ভাড়াটিয়াদের এসএমএস-এর লেখা। ছোট রাখুন: বাংলায় একটি এসএমএস প্রায় ৭০ অক্ষরের। */
return [
    'bill_issued' => 'প্রিয় :name, :place-এর :month মাসের বিল :bill_no, মোট :amount টাকা। পরিশোধের শেষ তারিখ: :due।',
    'payment_received' => 'প্রিয় :name, :date তারিখে :amount টাকা পেয়েছি (রসিদ :receipt)। ধন্যবাদ।:balance',
    'payment_balance' => ' বকেয়া: :balance টাকা।',
    'bill_due_soon' => 'অনুস্মারক: বিল :bill_no, :balance টাকা, :due তারিখে পরিশোধের শেষ দিন। সময়মতো পরিশোধ করুন।',
    'bill_overdue' => 'প্রিয় :name, বিল :bill_no (:balance টাকা) :due তারিখে পরিশোধযোগ্য ছিল। অনুগ্রহ করে দ্রুত পরিশোধ করুন।',
    'escalation_tasks_overdue' => ':building: :count টি চেকলিস্ট কাজ এখনো হয়নি, সবচেয়ে পুরনোটি :days দিন বা তার আগের।',
    'escalation_bills_overdue' => ':building: :count টি বিল (৳ :amount) :days দিন বা তার বেশি বকেয়া।',
    'escalation_complaints_stale' => ':building: :count টি অভিযোগ :days দিন পরেও খোলা আছে।',
    // হোয়াটসঅ্যাপ (মানুষ নিজে পাঠান, তাই এসএমএসের চেয়ে বড় হতে পারে)
    'wa_hello' => 'প্রিয় :name,',
    'wa_bill_due' => 'প্রিয় :name, :place-এর :month মাসের বিল :bill_no: মোট :total টাকা, পরিশোধ :paid টাকা, বকেয়া :balance টাকা। পরিশোধের শেষ তারিখ: :due। অনুগ্রহ করে সময়মতো পরিশোধ করুন। ধন্যবাদ। - :sender',
    'wa_bill_paid' => 'প্রিয় :name, :place-এর :month মাসের বিল :bill_no (:total টাকা) সম্পূর্ণ পরিশোধিত। ধন্যবাদ। - :sender',
    'wa_due' => 'প্রিয় :name, :place-এর আপনার মোট বকেয়া :total টাকা (:count টি বিল, সবচেয়ে পুরনোটি :oldest তারিখের)। অনুগ্রহ করে যত দ্রুত সম্ভব পরিশোধ করুন। ধন্যবাদ। - :sender',
    'escalation_budget_over' => ':building: :month মাসের বাজেটের চেয়ে :count টি খাতে মোট ৳ :amount বেশি খরচ হয়েছে (:percent% বা তার বেশি)।',
    'escalation_payables_overdue' => ':building: :count টি সরবরাহকারীর বিল (৳ :amount) :days দিন বা তার বেশি বকেয়া।',
    'escalation_vault_expiry' => ':building: ভল্টের :count টি নথির মেয়াদ শেষ হয়ে গেছে।',
    'head_office' => 'প্রধান কার্যালয়',
    'otp' => 'আপনার লগইন কোড :code। এটি :minutes মিনিট পর্যন্ত চলবে। কাউকে জানাবেন না।',
];
