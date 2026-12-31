<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\NumberSeries as Series;

/**
 * Gap-free, resettable document numbers (INV-2026-00001, RC-2026-00001 ...).
 * Call inside the same DB transaction that stores the document.
 */
class NumberSeries
{
    private const DEFAULTS = [
        'invoice' => ['prefix' => 'INV-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'receipt' => ['prefix' => 'RC-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'payment_request' => ['prefix' => 'PRQ-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'voucher' => ['prefix' => 'EXP-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'complaint' => ['prefix' => 'CMP-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'staff' => ['prefix' => 'EMP-', 'padding' => 4, 'reset_cycle' => 'never'],
        'po' => ['prefix' => 'PO-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'journal' => ['prefix' => 'JV-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'stock_receipt' => ['prefix' => 'GRN-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'stock_issue' => ['prefix' => 'ISS-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'stock_transfer' => ['prefix' => 'TRF-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'stock_adjustment' => ['prefix' => 'ADJ-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'project' => ['prefix' => 'PRJ-', 'padding' => 3, 'reset_cycle' => 'never'],
        'work_order' => ['prefix' => 'WO-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'labour_pay' => ['prefix' => 'LP-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'ra_bill' => ['prefix' => 'RA-', 'padding' => 5, 'reset_cycle' => 'yearly'],
        'requisition' => ['prefix' => 'RQ-', 'padding' => 5, 'reset_cycle' => 'yearly'], // construction material reqs
        'purchase_requisition' => ['prefix' => 'PR-', 'padding' => 5, 'reset_cycle' => 'yearly'], // inventory purchase reqs
        'ncr' => ['prefix' => 'NCR-', 'padding' => 4, 'reset_cycle' => 'yearly'],
        'rfi' => ['prefix' => 'RFI-', 'padding' => 4, 'reset_cycle' => 'yearly'],
        'vo' => ['prefix' => 'VO-', 'padding' => 4, 'reset_cycle' => 'yearly'],
    ];

    public function next(string $code, ?\DateTimeInterface $date = null): string
    {
        return DB::transaction(function () use ($code, $date) {
            $date ??= now();

            $series = Series::query()->where('code', $code)->whereNull('building_id')->lockForUpdate()->first()
                ?? Series::create(['code' => $code] + (self::DEFAULTS[$code] ?? ['prefix' => strtoupper($code).'-']))->fresh();

            $period = match ($series->reset_cycle) {
                'monthly' => $date->format('Y-m'),
                'yearly' => $date->format('Y'),
                default => null,
            };

            // every period has its own counter, so a back-dated document never reuses a number of another year
            $counter = DB::table('core_number_counters')->where('series_id', $series->id)->where('period', $period ?? '')->lockForUpdate()->first();
            $next = ($counter->last_number ?? 0) + 1;
            if ($counter) {
                DB::table('core_number_counters')->where('id', $counter->id)->update(['last_number' => $next, 'updated_at' => now()]);
            } else {
                DB::table('core_number_counters')->insert(['series_id' => $series->id, 'period' => $period ?? '', 'last_number' => $next, 'created_at' => now(), 'updated_at' => now()]);
            }

            // the series row still shows where things stand now (settings screen, old code)
            $series->last_number = $next;
            $series->current_period = $period;
            $series->save();

            $infix = $period && $series->reset_cycle !== 'never' ? $period.'-' : '';

            return $series->prefix.$infix.str_pad((string) $next, $series->padding, '0', STR_PAD_LEFT);
        });
    }

    public function peek(string $code, ?\DateTimeInterface $date = null): string
    {
        $date ??= now();
        $series = Series::query()->where('code', $code)->whereNull('building_id')->first();
        $defaults = self::DEFAULTS[$code] ?? ['prefix' => strtoupper($code).'-', 'padding' => 4, 'reset_cycle' => 'never'];
        $prefix = $series->prefix ?? $defaults['prefix'];
        $padding = $series->padding ?? $defaults['padding'];
        $reset = $series->reset_cycle ?? $defaults['reset_cycle'];
        $period = match ($reset) {
            'monthly' => $date->format('Y-m'),
            'yearly' => $date->format('Y'),
            default => null,
        };
        $last = 0;
        if ($series) {
            $last = (int) (DB::table('core_number_counters')->where('series_id', $series->id)->where('period', $period ?? '')->value('last_number') ?? 0);
        }
        $infix = $period && $reset !== 'never' ? $period.'-' : '';

        return $prefix.$infix.str_pad((string) ($last + 1), $padding, '0', STR_PAD_LEFT);
    }

    /** Keep the staff counter at least as high as a typed EMP number, so the next auto ID does not repeat it. */
    public function remember(string $code, string $value): void
    {
        $defaults = self::DEFAULTS[$code] ?? ['prefix' => strtoupper($code).'-'];
        $series = Series::query()->where('code', $code)->whereNull('building_id')->first()
            ?? Series::create(['code' => $code] + $defaults)->fresh();
        $prefix = (string) $series->prefix;
        if ($prefix === '' || ! str_starts_with($value, $prefix)) {
            return;
        }
        $number = (int) substr($value, strlen($prefix));
        if ($number < 1) {
            return;
        }

        DB::transaction(function () use ($series, $number) {
            $counter = DB::table('core_number_counters')->where('series_id', $series->id)->where('period', '')->lockForUpdate()->first();
            $last = (int) ($counter->last_number ?? 0);
            if ($number <= $last) {
                return;
            }
            if ($counter) {
                DB::table('core_number_counters')->where('id', $counter->id)->update(['last_number' => $number, 'updated_at' => now()]);
            } else {
                DB::table('core_number_counters')->insert(['series_id' => $series->id, 'period' => '', 'last_number' => $number, 'created_at' => now(), 'updated_at' => now()]);
            }
            $series->last_number = $number;
            $series->save();
        });
    }
}
