<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\MeterReading;
use Modules\Rental\Models\UtilityRate;

/**
 * Meter readings -> consumption -> money.
 *   recordReading      one reading per meter and billing month (roll-over / replaced meters handled)
 *   cost               tariff: flat or slab, service charge, minimum charge, VAT
 *   addBillItems       puts the readings of a tenant's unit on that tenant's bill
 *   reconcile          main meter vs sum of the sub-meters (finds leaks, theft, missing readings)
 */
class UtilityService
{
    /** A month more than this many times its recent average is flagged for a second look. */
    public const HIGH_FACTOR = 2.0;

    /**
     * @param  array{reading: numeric, reading_date: string, special?: ?string, note?: ?string}  $data
     */
    public function recordReading(Meter $meter, string $month, array $data, User $by, ?UploadedFile $photo = null): MeterReading
    {
        return DB::transaction(function () use ($meter, $month, $data, $by, $photo) {
            $meter = Meter::query()->lockForUpdate()->findOrFail($meter->id);
            if (! $meter->is_active) {
                throw ValidationException::withMessages(['meter_id' => 'This meter is not active.']);
            }

            $existing = MeterReading::where('meter_id', $meter->id)->where('billing_month', $month)->first();
            if ($existing && $existing->billItem()->exists()) {
                throw ValidationException::withMessages(['reading' => 'This reading is already on a bill and cannot be changed.']);
            }
            if (MeterReading::where('meter_id', $meter->id)->where('billing_month', '>', $month)->exists()) {
                throw ValidationException::withMessages(['reading' => 'A later month already has a reading, so this month is closed.']);
            }

            $before = MeterReading::where('meter_id', $meter->id)->where('billing_month', '<', $month)->orderByDesc('billing_month')->limit(3)->get();
            $special = $data['special'] ?? null;
            $reading = (float) $data['reading'];
            $max = 10 ** (int) $meter->digits;

            if ($reading >= $max) {
                throw ValidationException::withMessages(['reading' => "This meter has only {$meter->digits} digits."]);
            }

            $previous = $special === 'replaced' ? 0.0 : (float) ($before->first()?->reading ?? $meter->initial_reading);

            if ($special === 'rollover') {
                $raw = ($max - $previous) + $reading;
            } else {
                if ($reading < $previous) {
                    throw ValidationException::withMessages(['reading' => 'The reading is lower than the previous one ('.rtrim(rtrim(number_format($previous, 3, '.', ''), '0'), '.').'). If the meter went past its highest number choose "Rolled over"; if it was replaced choose "New meter".']);
                }
                $raw = $reading - $previous;
            }
            $consumption = round($raw * (float) $meter->multiplier, 3);

            $values = [
                'reading_date' => $data['reading_date'],
                'reading' => $reading,
                'previous_reading' => $previous,
                'consumption' => $consumption,
                'special' => $special,
                'flag' => $this->flag($consumption, $before),
                'note' => $data['note'] ?? null,
                'entered_by' => $by->id,
            ];
            if ($photo) {
                $values['photo_path'] = $photo->store('meter-photos', 'local');
            }

            return $existing
                ? tap($existing)->update($values)
                : MeterReading::create($values + ['meter_id' => $meter->id, 'billing_month' => $month]);
        });
    }

    /** "high" = far above the recent average, "zero" = nothing used although it normally is. */
    private function flag(float $consumption, $before): ?string
    {
        $avg = $before->isEmpty() ? 0.0 : (float) $before->avg(fn ($r) => (float) $r->consumption);
        if ($avg <= 0) {
            return null;
        }
        if ($consumption <= 0) {
            return 'zero';
        }

        return $consumption > $avg * self::HIGH_FACTOR ? 'high' : null;
    }

    // ---- tariff ----------------------------------------------------------

    public function rateFor(int $buildingId, string $type, string $month): ?UtilityRate
    {
        $start = Carbon::createFromFormat('!Y-m', $month)->startOfMonth()->toDateString();

        return UtilityRate::query()->where('is_active', true)->where('type', $type)
            ->whereDate('effective_from', '<=', $start)
            ->where(fn ($q) => $q->where('building_id', $buildingId)->orWhereNull('building_id'))
            ->orderByRaw('building_id IS NULL')->orderByDesc('effective_from')->orderByDesc('id')
            ->first();
    }

    /** Amount (in cents) for this many units. */
    public function cost(UtilityRate $rate, float $units): int
    {
        $energy = $rate->mode === 'slab' ? $this->slabEnergy($rate->slabs ?? [], $units) : (int) round($units * (float) $rate->rate * 100);
        $usage = max($energy, Money::cents($rate->min_charge));
        $subtotal = $usage + Money::cents($rate->service_charge);

        return $subtotal + (int) round($subtotal * ((float) $rate->vat_pct) / 100);
    }

    /** @param  list<array{up_to: numeric|null, rate: numeric}>  $slabs */
    private function slabEnergy(array $slabs, float $units): int
    {
        if ($slabs === []) {
            return 0;
        }
        usort($slabs, fn ($a, $b) => ($a['up_to'] ?? INF) <=> ($b['up_to'] ?? INF));

        $cents = 0.0;
        $remaining = $units;
        $from = 0.0;
        foreach ($slabs as $slab) {
            $to = $slab['up_to'] === null ? INF : (float) $slab['up_to'];
            $take = min($remaining, $to - $from);
            if ($take > 0) {
                $cents += $take * (float) $slab['rate'] * 100;
                $remaining -= $take;
            }
            $from = $to;
            if ($remaining <= 0) {
                break;
            }
        }
        // units above the last band are charged at the last band's rate
        if ($remaining > 0) {
            $cents += $remaining * (float) end($slabs)['rate'] * 100;
        }

        return (int) round($cents);
    }

    // ---- billing ---------------------------------------------------------

    /**
     * Add a line for every not-yet-billed reading of the lease's unit. Safe to call again
     * (a reading is billed once) - returns how many lines were added.
     */
    public function addBillItems(Bill $bill, Lease $lease): int
    {
        $added = 0;

        $meters = Meter::query()->where('unit_id', $lease->unit_id)->where('is_active', true)->where('is_billable', true)->orderBy('type')->orderBy('id')->get();

        foreach ($meters as $meter) {
            $reading = MeterReading::where('meter_id', $meter->id)->where('billing_month', $bill->billing_month)->first();
            if (! $reading || $reading->billItem()->exists()) {
                continue;
            }

            $rate = $this->rateFor($bill->building_id, $meter->type, $bill->billing_month);
            if (! $rate) {
                continue;   // no tariff yet - the reading stays unbilled until one is set and the draft refreshed
            }

            $amount = $this->cost($rate, (float) $reading->consumption);
            $units = (float) $reading->consumption;
            $bill->items()->create([
                'kind' => 'utility',
                'meter_reading_id' => $reading->id,
                'description' => sprintf('%s (%s): %s → %s = %s %s', ucfirst($meter->type), $meter->meter_no, $this->n($reading->previous_reading), $this->n($reading->reading), $this->n($units), $meter->unitLabel()),
                'qty' => $units,
                'rate' => Money::fmt($units > 0 ? (int) round($amount / $units) : $amount),
                'amount' => Money::fmt($amount),
            ]);
            $added++;
        }

        return $added;
    }

    private function n(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.') ?: '0';
    }

    // ---- reconciliation --------------------------------------------------

    /**
     * Main meter against the sum of everything fed from it.
     *
     * @return array<string, mixed>
     */
    public function reconcile(int $buildingId, string $month, string $type): array
    {
        $meters = Meter::query()->where('building_id', $buildingId)->where('type', $type)->where('is_active', true)->get();
        $readings = MeterReading::query()->whereIn('meter_id', $meters->pluck('id'))->where('billing_month', $month)->get()->keyBy('meter_id');

        $main = $meters->where('is_main', true);
        $subs = $meters->where('is_main', false);

        $mainUnits = (float) $main->sum(fn ($m) => (float) ($readings[$m->id]->consumption ?? 0));
        $subUnits = (float) $subs->sum(fn ($m) => (float) ($readings[$m->id]->consumption ?? 0));
        $missing = $meters->filter(fn ($m) => ! isset($readings[$m->id]))->map(fn ($m) => ['id' => $m->id, 'meter_no' => $m->meter_no, 'name' => $m->name, 'is_main' => $m->is_main])->values()->all();

        $loss = round($mainUnits - $subUnits, 3);
        $lossPct = $mainUnits > 0 ? round($loss * 100 / $mainUnits, 1) : null;
        $threshold = (float) config('cpms.utility_loss_pct', 15);

        $status = match (true) {
            $main->isEmpty() => 'no_main',
            $missing !== [] => 'incomplete',
            $lossPct === null => 'no_usage',
            $lossPct < 0 || $lossPct > $threshold => 'check',
            default => 'ok',
        };

        return [
            'type' => $type,
            'main_units' => $mainUnits,
            'sub_units' => $subUnits,
            'loss' => $loss,
            'loss_pct' => $lossPct,
            'threshold' => $threshold,
            'missing' => $missing,
            'sub_count' => $subs->count(),
            'status' => $status,
        ];
    }
}
