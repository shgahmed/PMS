<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\BillItem;
use Modules\Rental\Models\OtherIncome;

/**
 * What the accountant needs for the tax papers: rental income per building, the VAT on commercial rent, the holding
 * tax that was paid and the other running costs - for a financial year or any period. The rates are settings
 * (config/cpms.php, "tax"), not law: they are to be checked with the accountant.
 */
class TaxReport extends AbstractReport
{
    public function key(): string
    {
        return 'tax';
    }

    public function permission(): string
    {
        return 'rental.reports.view';
    }

    public function filters(): array
    {
        return ['building', 'period'];
    }

    /** The financial year that is running now. */
    public function defaultPeriod(): array
    {
        return $this->year($this->currentYearStart());
    }

    /** The running year and the two before it. */
    public function presets(): array
    {
        $out = [];
        for ($i = 0; $i < 3; $i++) {
            $start = $this->currentYearStart() - $i;
            [$from, $to] = $this->year($start);
            $out[] = [__('reports.tax_year', ['years' => $this->yearName($start)]), $from, $to];
        }

        return $out;
    }

    public function build(User $user, array $filters): array
    {
        $selection = $filters['building'] ?? null;
        $ids = $this->buildingIds($user, $selection);
        $head = $this->withHeadOffice($user, $selection);
        $onlyHead = $this->onlyHeadOffice($selection);
        if ($onlyHead) {
            $ids = [];
        }

        $from = $filters['from']->toDateString();
        $dayAfter = $filters['to']->copy()->addDay()->toDateString();
        $fromMonth = $filters['from']->format('Y-m');
        $toMonth = $filters['to']->format('Y-m');

        $percent = (float) config('cpms.tax.vat_percent', 0);
        $inclusive = (bool) config('cpms.tax.vat_inclusive', false);
        $vatCategories = (array) config('cpms.tax.vat_categories', ['commercial']);
        $holdingName = (string) config('cpms.tax.holding_tax_category', 'Government / Tax');

        // rent and service charge billed for the months of the period (bills that were issued, whatever has been paid since)
        $rent = $service = $base = [];
        foreach (BillItem::query()
            ->join('rental_bills as b', 'b.id', '=', 'rental_bill_items.bill_id')
            ->join('rental_units as u', 'u.id', '=', 'b.unit_id')
            ->whereIn('b.building_id', $ids)->whereIn('b.status', ['issued', 'partial', 'paid'])
            ->where('b.billing_month', '>=', $fromMonth)->where('b.billing_month', '<=', $toMonth)
            ->whereIn('rental_bill_items.kind', ['rent', 'service'])
            ->selectRaw('b.building_id as building_id, u.category as category, rental_bill_items.kind as kind, sum(rental_bill_items.amount) as s')
            ->groupBy('b.building_id', 'u.category', 'rental_bill_items.kind')->get() as $r) {
            $cents = Money::cents($r->s);
            $r->kind === 'rent' ? $rent[$r->building_id] = ($rent[$r->building_id] ?? 0) + $cents : $service[$r->building_id] = ($service[$r->building_id] ?? 0) + $cents;
            if (in_array($r->category, $vatCategories, true)) {
                $base[$r->building_id] = ($base[$r->building_id] ?? 0) + $cents;
            }
        }

        $other = OtherIncome::query()->whereIn('building_id', $ids)->where('date', '>=', $from)->where('date', '<', $dayAfter)
            ->selectRaw('building_id, sum(amount) as s')->groupBy('building_id')->pluck('s', 'building_id');

        $holding = $costs = [];
        $expenses = Expense::query()->join('core_expense_categories as c', 'c.id', '=', 'core_expenses.category_id')
            ->where('core_expenses.status', 'approved')->where('c.type', 'operating')
            ->where('core_expenses.date', '>=', $from)->where('core_expenses.date', '<', $dayAfter)
            ->where(function ($q) use ($ids, $head) {
                $q->whereIn('core_expenses.building_id', $ids);
                if ($head) {
                    $q->orWhereNull('core_expenses.building_id');
                }
            })
            ->selectRaw('core_expenses.building_id as building_id, c.name as category, sum(core_expenses.amount) as s')
            ->groupBy('core_expenses.building_id', 'c.name')->get();
        foreach ($expenses as $e) {
            $key = $e->building_id ?? 0;
            if ($e->category === $holdingName) {
                $holding[$key] = ($holding[$key] ?? 0) + Money::cents($e->s);
            } else {
                $costs[$key] = ($costs[$key] ?? 0) + Money::cents($e->s);
            }
        }

        $names = Building::query()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id')->all();
        if ($head) {
            $names[0] = $this->headOfficeLabel();
        }

        $t = array_fill_keys(['rent', 'service', 'other', 'gross', 'base', 'vat', 'holding', 'costs', 'surplus'], 0);
        $rows = [];
        foreach ($names as $id => $name) {
            $line = [
                'rent' => $rent[$id] ?? 0,
                'service' => $service[$id] ?? 0,
                'other' => Money::cents($other[$id] ?? 0),
                'base' => $base[$id] ?? 0,
                'holding' => $holding[$id] ?? 0,
                'costs' => $costs[$id] ?? 0,
            ];
            if (array_sum($line) === 0) {
                continue;
            }
            $line['gross'] = $line['rent'] + $line['service'] + $line['other'];
            $line['vat'] = $this->vat($line['base'], $percent, $inclusive);
            $line['surplus'] = $line['gross'] - $line['holding'] - $line['costs'] - ($inclusive ? $line['vat'] : 0);

            foreach ($t as $k => $v) {
                $t[$k] += $line[$k];
            }
            $rows[] = ['building' => $name] + array_map(fn ($c) => Money::fmt($c), $line);
        }

        $columns = [$this->col('building'), $this->col('rent', 'money'), $this->col('service', 'money'), $this->col('other_income', 'money'), $this->col('gross', 'money')];
        if ($percent > 0) {
            $columns[] = $this->col('vat_base', 'money');
            $columns[] = $this->col('vat', 'money');
        }
        array_push($columns, $this->col('holding_tax', 'money'), $this->col('costs', 'money'), $this->col('surplus', 'money'));

        $totals = ['rent' => Money::fmt($t['rent']), 'service' => Money::fmt($t['service']), 'other_income' => Money::fmt($t['other']), 'gross' => Money::fmt($t['gross']),
            'vat_base' => Money::fmt($t['base']), 'vat' => Money::fmt($t['vat']), 'holding_tax' => Money::fmt($t['holding']), 'costs' => Money::fmt($t['costs']), 'surplus' => Money::fmt($t['surplus'])];

        return [
            'columns' => $columns,
            'rows' => array_map(fn ($r) => $r + ['other_income' => $r['other'], 'vat_base' => $r['base'], 'holding_tax' => $r['holding']], $rows),
            'totals' => $totals,
            'note' => $this->note($percent, $inclusive, $vatCategories, $holdingName),
        ];
    }

    /** Tax inside an amount that contains it, or on top of one that does not (cents). */
    private function vat(int $base, float $percent, bool $inclusive): int
    {
        if ($percent <= 0 || $base <= 0) {
            return 0;
        }

        return (int) round($inclusive ? $base * $percent / (100 + $percent) : $base * $percent / 100);
    }

    private function note(float $percent, bool $inclusive, array $categories, string $holdingName): string
    {
        $parts = [__('reports.tax.basis')];
        if ($percent > 0) {
            $parts[] = __($inclusive ? 'reports.tax.vat_inclusive' : 'reports.tax.vat_exclusive', ['percent' => rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.'), 'categories' => implode(', ', $categories)]);
        }
        $parts[] = __('reports.tax.holding', ['category' => $holdingName]);
        $parts[] = __('reports.tax.surplus');

        return implode(' ', $parts);
    }

    /** The year (named by the calendar year it starts in) the date falls in. */
    private function currentYearStart(): int
    {
        $startMonth = $this->startMonth();

        return today()->month >= $startMonth ? today()->year : today()->year - 1;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function year(int $startYear): array
    {
        $from = Carbon::create($startYear, $this->startMonth(), 1)->startOfDay();

        return [$from, $from->copy()->addYear()->subDay()];
    }

    private function yearName(int $startYear): string
    {
        return $this->startMonth() === 1 ? (string) $startYear : $startYear.'-'.substr((string) ($startYear + 1), -2);
    }

    private function startMonth(): int
    {
        return max(1, min(12, (int) config('cpms.tax.fiscal_year_start_month', 7)));
    }
}
