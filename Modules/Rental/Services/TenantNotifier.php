<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Modules\Core\Models\Building;
use Modules\Core\Services\MessageService;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Throwable;

/** What the tenant is told, and when. Every method is safe to call: a text must never break a bill or a payment. */
class TenantNotifier
{
    public function __construct(private readonly MessageService $sms) {}

    private function locale(): string
    {
        return (string) config('cpms.sms.locale', 'bn');
    }

    private function t(string $key, array $vars = []): string
    {
        return __("messages.$key", $vars, $this->locale());
    }

    private function amount(float|int|string $v): string
    {
        return number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 2);
    }

    public function billIssued(Bill $bill): void
    {
        $this->safely(function () use ($bill) {
            $bill->loadMissing(['tenant', 'unit', 'building']);
            $body = $this->t('bill_issued', [
                'name' => $bill->tenant->name, 'bill_no' => $bill->bill_no, 'month' => $bill->billing_month,
                'place' => trim($bill->building?->name.' '.$bill->unit?->unit_no),
                'amount' => $this->amount($bill->total), 'due' => $bill->due_date->format('d M Y'),
            ]);
            $this->sms->send('bill_issued', $bill->tenant->phone, $body, $this->ctx($bill, $bill->tenant));
        });
    }

    public function paymentReceived(Payment $payment): void
    {
        $this->safely(function () use ($payment) {
            if ($payment->method === 'deposit') {
                return;
            }
            $payment->loadMissing('tenant');
            $due = $this->tenantDue($payment->tenant_id, $payment->building_id);
            $body = $this->t('payment_received', [
                'name' => $payment->tenant->name, 'amount' => $this->amount($payment->amount), 'date' => $payment->date->format('d M Y'),
                'receipt' => $payment->receipt_no,
                'balance' => $due > 0 ? $this->t('payment_balance', ['balance' => $this->amount($due)]) : '',
            ]);
            $this->sms->send('payment_received', $payment->tenant->phone, $body, [
                'building_id' => $payment->building_id, 'name' => $payment->tenant->name, 'ref_type' => 'payment', 'ref_id' => $payment->id,
            ] + $this->optOut($payment->tenant));
        });
    }

    /**
     * Daily job: a nudge a few days before the due date, then a repeated one while the bill stays unpaid.
     *
     * @return array{soon: int, overdue: int}
     */
    public function sendReminders(): array
    {
        $count = ['soon' => 0, 'overdue' => 0];
        if (! $this->sms->enabled()) {
            return $count;
        }

        // A tenant who opted out is left out here (not logged), so the daily job does not write a 'skipped' line for them every day.
        $open = fn () => Bill::query()->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->with(['tenant', 'building'])
            ->whereHas('tenant', fn ($t) => $t->where('sms_opt_out', false));

        $soonOn = today()->addDays((int) config('cpms.sms.remind_days_before', 3))->toDateString();
        foreach ($open()->whereDate('due_date', $soonOn)->get() as $bill) {
            if (! $this->sms->normalizePhone($bill->tenant->phone) || $this->sms->alreadySent('bill_due_soon', 'bill', $bill->id)) {
                continue;
            }
            $this->safely(function () use ($bill, &$count) {
                $this->sms->send('bill_due_soon', $bill->tenant->phone, $this->t('bill_due_soon', [
                    'bill_no' => $bill->bill_no, 'balance' => $this->amount($bill->balance), 'due' => $bill->due_date->format('d M Y'),
                ]), $this->ctx($bill, $bill->tenant));
                $count['soon']++;
            });
        }

        $repeat = (int) config('cpms.sms.overdue_repeat_days', 7);
        $max = (int) config('cpms.sms.overdue_max', 4);
        foreach ($open()->whereDate('due_date', '<', today()->toDateString())->get() as $bill) {
            if (! $this->sms->normalizePhone($bill->tenant->phone) || $this->sms->alreadySent('bill_overdue', 'bill', $bill->id, $repeat) || $this->sms->countSent('bill_overdue', 'bill', $bill->id) >= $max) {
                continue;
            }
            $this->safely(function () use ($bill, &$count) {
                $this->sms->send('bill_overdue', $bill->tenant->phone, $this->t('bill_overdue', [
                    'name' => $bill->tenant->name, 'bill_no' => $bill->bill_no, 'balance' => $this->amount($bill->balance), 'due' => $bill->due_date->format('d M Y'),
                ]), $this->ctx($bill, $bill->tenant));
                $count['overdue']++;
            });
        }

        return $count;
    }

    /** @return Collection<int, Tenant> the tenants a manual message can go to */
    public function audience(Building $building, string $who): Collection
    {
        $ids = $who === 'dues'
            ? Bill::query()->where('building_id', $building->id)->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->pluck('tenant_id')
            : Lease::query()->where('building_id', $building->id)->whereIn('status', Lease::HOLDING)->pluck('tenant_id');

        return Tenant::query()->whereIn('id', $ids->unique())->orderBy('name')->get();
    }

    /**
     * A message written by a person. {name} in the text becomes the tenant's name.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function announce(Building $building, string $who, string $text, User $by): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($this->audience($building, $who) as $tenant) {
            $message = $this->sms->send('manual', $tenant->phone, str_replace('{name}', $tenant->name, $text), [
                'building_id' => $building->id, 'name' => $tenant->name, 'ref_type' => 'tenant', 'ref_id' => $tenant->id, 'user_id' => $by->id,
            ] + $this->optOut($tenant));
            if ($message) {
                $result[$message->status === 'sent' ? 'sent' : ($message->status === 'failed' ? 'failed' : 'skipped')]++;
            }
        }

        return $result;
    }

    private function tenantDue(int $tenantId, int $buildingId): float
    {
        return (float) Bill::query()->where('tenant_id', $tenantId)->where('building_id', $buildingId)
            ->whereIn('status', Bill::OPEN)->sum('balance');
    }

    /** @return array{building_id: int, name: string, ref_type: string, ref_id: int} */
    private function ctx(Bill $bill, Tenant $tenant): array
    {
        return ['building_id' => $bill->building_id, 'name' => $tenant->name, 'ref_type' => 'bill', 'ref_id' => $bill->id] + $this->optOut($tenant);
    }

    /** @return array{skip?: string} */
    private function optOut(Tenant $tenant): array
    {
        return $tenant->sms_opt_out ? ['skip' => 'Tenant opted out of SMS.'] : [];
    }

    private function safely(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
