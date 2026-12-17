<?php

namespace Modules\Core\Services;

use Modules\Core\Models\Message;
use Modules\Core\Services\Sms\SmsGateway;
use Throwable;

/**
 * The one door every SMS goes through. It never throws: a failed text must not undo a payment or a bill.
 * Everything that is tried is written to core_messages, so the log tells what the tenants were told.
 */
class MessageService
{
    public function __construct(private readonly SmsGateway $gateway) {}

    public function enabled(): bool
    {
        return (bool) config('cpms.sms.enabled');
    }

    /**
     * Turn a Bangladeshi number (01712-345678, +8801712345678, 8801712345678) into 8801712345678.
     * Returns null when it does not look like a mobile number.
     */
    public function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '' || $digits === null) {
            return null;
        }
        $cc = (string) config('cpms.sms.country_code', '880');

        if (str_starts_with($digits, $cc) && strlen($digits) === strlen($cc) + 10) {
            return $digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return $cc.substr($digits, 1);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            return $cc.$digits;
        }

        return null;
    }

    /**
     * @param  array{building_id?: ?int, name?: ?string, ref_type?: ?string, ref_id?: ?int, user_id?: ?int, force?: bool, log_body?: string, skip?: string}  $context
     * $context['force'] sends even when SMS is switched off (login codes); $context['log_body'] is what the log keeps instead of the real text.
     * $context['skip'] is a reason not to send (for example the tenant opted out): the attempt is logged as skipped, nothing goes out.
     *
     * @return Message|null null when SMS is switched off
     */
    public function send(string $event, ?string $phone, string $body, array $context = []): ?Message
    {
        if (! $this->enabled() && empty($context['force'])) {
            return null;
        }

        $to = $this->normalizePhone($phone);
        $message = Message::create([
            'building_id' => $context['building_id'] ?? null,
            'channel' => 'sms',
            'event' => $event,
            'recipient_name' => $context['name'] ?? null,
            'recipient_phone' => $to ?? ($phone !== null && $phone !== '' ? mb_substr($phone, 0, 30) : null),
            'ref_type' => $context['ref_type'] ?? null,
            'ref_id' => $context['ref_id'] ?? null,
            'body' => $context['log_body'] ?? $body,   // a login code is logged masked
            'status' => 'queued',
            'provider' => $this->gateway->name(),
            'created_by' => $context['user_id'] ?? null,
        ]);

        if (! empty($context['skip']) && empty($context['force'])) {
            $message->update(['status' => 'skipped', 'error' => mb_substr((string) $context['skip'], 0, 250)]);

            return $message;
        }

        if ($to === null) {
            $message->update(['status' => 'skipped', 'error' => 'No valid mobile number.']);

            return $message;
        }

        try {
            $ref = $this->gateway->send($to, $body);
            $message->update(['status' => 'sent', 'sent_at' => now(), 'provider_ref' => $ref]);
        } catch (Throwable $e) {
            report($e);
            $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 250)]);
        }

        return $message;
    }

    /** Was this event already sent (or tried) for this record within the last N days? */
    public function alreadySent(string $event, string $refType, int $refId, ?int $withinDays = null): bool
    {
        return Message::query()
            ->where('event', $event)->where('ref_type', $refType)->where('ref_id', $refId)
            ->where('status', '!=', 'skipped')
            ->when($withinDays !== null, fn ($q) => $q->where('created_at', '>=', now()->subDays($withinDays)))
            ->exists();
    }

    public function countSent(string $event, string $refType, int $refId): int
    {
        return Message::query()->where('event', $event)->where('ref_type', $refType)->where('ref_id', $refId)->where('status', 'sent')->count();
    }

    /** Send again a message that failed. */
    public function retry(Message $message): Message
    {
        if ($message->status !== 'failed' || $message->event === 'otp') {   // a login code is never re-sent: it is masked in the log
            return $message;
        }
        $to = $this->normalizePhone($message->recipient_phone);

        try {
            $ref = $this->gateway->send((string) $to, $message->body);
            $message->update(['status' => 'sent', 'sent_at' => now(), 'provider_ref' => $ref, 'error' => null]);
        } catch (Throwable $e) {
            report($e);
            $message->update(['error' => mb_substr($e->getMessage(), 0, 250)]);
        }

        return $message;
    }
}
