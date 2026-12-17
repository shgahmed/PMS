<?php

namespace Modules\Rental\Services;

use Modules\Core\Services\MessageService;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Tenant;

/**
 * Click-to-chat links (wa.me). Nothing is sent by the server: the person opens WhatsApp with the text already written
 * and presses send themselves, so no gateway, no cost, and the tenant can answer in the same chat.
 */
class WhatsAppLink
{
    public function __construct(private readonly MessageService $phones) {}

    private function t(string $key, array $vars = []): string
    {
        return __("messages.$key", $vars, (string) config('cpms.sms.locale', 'bn'));
    }

    private function amount(float|int|string $v): string
    {
        return number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 2);
    }

    /** The number WhatsApp should open: the tenant's WhatsApp number, else their phone. Null when neither is a mobile number. */
    public function number(Tenant $tenant): ?string
    {
        return $this->phones->normalizePhone($tenant->whatsapp) ?? $this->phones->normalizePhone($tenant->phone);
    }

    public function url(?string $number, string $text): ?string
    {
        return $number ? 'https://wa.me/'.$number.'?text='.rawurlencode($text) : null;
    }

    /** Just open the chat with a greeting. */
    public function forTenant(Tenant $tenant): ?string
    {
        return $this->url($this->number($tenant), $this->t('wa_hello', ['name' => $tenant->name]));
    }

    /** A bill: a reminder while something is unpaid, a plain copy once it is paid. Drafts and cancelled bills have nothing to send. */
    public function forBill(Bill $bill): ?string
    {
        if (! in_array($bill->status, ['issued', 'partial', 'paid'], true)) {
            return null;
        }
        $bill->loadMissing(['tenant', 'unit', 'building']);
        if (! $bill->tenant) {
            return null;
        }

        $vars = [
            'name' => $bill->tenant->name, 'bill_no' => $bill->bill_no, 'month' => $bill->billing_month,
            'place' => trim($bill->building?->name.' '.$bill->unit?->unit_no),
            'total' => $this->amount($bill->total), 'paid' => $this->amount($bill->paid_amount), 'balance' => $this->amount($bill->balance),
            'due' => $bill->due_date->format('d M Y'), 'sender' => (string) config('app.name'),
        ];

        return $this->url($this->number($bill->tenant), $this->t((float) $bill->balance > 0 ? 'wa_bill_due' : 'wa_bill_paid', $vars));
    }

    /** One line per tenant on the due board: everything they still owe in a flat. */
    public function forDue(Tenant $tenant, string $place, string $total, int $bills, string $oldestDue): ?string
    {
        return $this->url($this->number($tenant), $this->t('wa_due', [
            'name' => $tenant->name, 'place' => $place, 'total' => $this->amount($total), 'count' => $bills,
            'oldest' => date('d M Y', strtotime($oldestDue)), 'sender' => (string) config('app.name'),
        ]));
    }
}
