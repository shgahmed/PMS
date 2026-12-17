<?php

namespace Modules\Rental\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Rental\Models\TaskTemplate;

/** A sensible starter checklist for every building. Only runs while there are no templates at all. */
class TaskTemplateSeeder extends Seeder
{
    public function run(): void
    {
        if (TaskTemplate::withTrashed()->exists()) {
            return;
        }

        // [title, title_bn, role, frequency, meta, end_time, input_type, input_label, photo, priority]
        $rows = [
            ['Main gate & CCTV check', 'প্রধান গেট ও সিসিটিভি পরীক্ষা', 'guard', 'daily', null, '09:00', 'pass_fail', null, false, 'high'],
            ['Night round of the building', 'রাতের টহল', 'guard', 'daily', null, '23:00', 'check', null, false, 'normal'],
            ['Stairs & corridor cleaning', 'সিঁড়ি ও করিডোর পরিষ্কার', 'cleaner', 'daily', null, '10:00', 'check', null, true, 'normal'],
            ['Garbage cleared', 'ময়লা অপসারণ', 'cleaner', 'daily', null, '11:00', 'check', null, false, 'normal'],
            ['Lift working', 'লিফট চালু আছে', 'caretaker', 'daily', null, '10:00', 'pass_fail', null, false, 'high'],
            ['Water tank & pump check', 'পানির ট্যাংক ও পাম্প পরীক্ষা', 'caretaker', 'daily', null, '10:00', 'pass_fail', null, false, 'high'],
            ['Generator fuel level', 'জেনারেটরের তেলের পরিমাণ', 'caretaker', 'daily', null, '18:00', 'number', 'Litres', false, 'normal'],
            ['Common area lights', 'কমন এরিয়ার বাতি', 'caretaker', 'daily', null, '19:00', 'pass_fail', null, false, 'normal'],
            ['Roof & drain check', 'ছাদ ও ড্রেন পরিদর্শন', 'caretaker', 'weekly', ['weekday' => 5], '17:00', 'check', null, true, 'normal'],
            ['Fire extinguisher check', 'অগ্নিনির্বাপক যন্ত্র পরীক্ষা', 'building_manager', 'monthly', ['day_of_month' => 1], '17:00', 'pass_fail', null, true, 'high'],
        ];

        foreach ($rows as $i => [$title, $bn, $role, $freq, $meta, $end, $input, $label, $photo, $priority]) {
            TaskTemplate::create([
                'title' => $title, 'title_bn' => $bn, 'role' => $role, 'frequency' => $freq, 'frequency_meta' => $meta,
                'end_time' => $end, 'input_type' => $input, 'input_label' => $label, 'photo_required' => $photo,
                'priority' => $priority, 'sort_order' => $i + 1,
            ]);
        }
    }
}
