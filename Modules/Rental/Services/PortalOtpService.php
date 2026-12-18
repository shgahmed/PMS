<?php

namespace Modules\Rental\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Services\MessageService;
use Modules\Rental\Models\Tenant;

/**
 * Passwordless login for tenants: a 6-digit code is texted to the number we hold for them.
 * The answer to "send me a code" is the same whether or not the number is known, so the form
 * cannot be used to find out who rents from us.
 */
class PortalOtpService
{
    public function __construct(private readonly MessageService $sms) {}

    /** The tenant who owns this number (phone, alt phone or WhatsApp), if any. */
    public function findTenant(string $phone): ?Tenant
    {
        $normalized = $this->sms->normalizePhone($phone);
        if ($normalized === null) {
            return null;
        }

        // Ambiguous numbers must not log anyone in — uniqueness on phone is enforced on create/update.
        $matches = Tenant::query()->whereHas('leases')->orderBy('id')->get(['id', 'name', 'phone', 'alt_phone', 'whatsapp'])
            ->filter(fn (Tenant $t) => in_array($normalized, array_filter([
                $this->sms->normalizePhone($t->phone), $this->sms->normalizePhone($t->alt_phone), $this->sms->normalizePhone($t->whatsapp),
            ]), true))
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @return 'sent'|'wait'|'invalid' 'sent' is also returned for numbers we do not know
     */
    public function request(string $phone, ?string $ip = null): string
    {
        $normalized = $this->sms->normalizePhone($phone);
        if ($normalized === null) {
            return 'invalid';
        }

        $resend = "portal-otp-wait:$normalized";
        $hourly = "portal-otp-hour:$normalized";
        if (RateLimiter::tooManyAttempts($resend, 1) || RateLimiter::tooManyAttempts($hourly, (int) config('cpms.portal.otp_per_hour', 5))) {
            return 'wait';
        }
        RateLimiter::hit($resend, (int) config('cpms.portal.otp_resend_seconds', 60));
        RateLimiter::hit($hourly, 3600);

        $tenant = $this->findTenant($phone);
        if ($tenant) {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $minutes = (int) config('cpms.portal.otp_minutes', 10);

            DB::table('rental_portal_otps')->where('phone', $normalized)->whereNull('consumed_at')->update(['consumed_at' => now()]);   // older codes die
            DB::table('rental_portal_otps')->insert([
                'tenant_id' => $tenant->id, 'phone' => $normalized, 'code_hash' => $this->hash($code),
                'expires_at' => now()->addMinutes($minutes), 'ip' => $ip, 'created_at' => now(),
            ]);

            $text = fn (string $c) => __('messages.otp', ['code' => $c, 'minutes' => $minutes], (string) config('cpms.sms.locale', 'bn'));
            $this->sms->send('otp', $normalized, $text($code), [
                'name' => $tenant->name, 'ref_type' => 'tenant', 'ref_id' => $tenant->id,
                'force' => true,                       // a login code is sent even if marketing / reminder SMS are off
                'log_body' => $text('••••••'),         // never keep the code itself in the message log
            ]);
        }

        return 'sent';
    }

    /** Check a code. A wrong guess burns one of the attempts; a right one is used up. */
    public function verify(string $phone, string $code): ?Tenant
    {
        $normalized = $this->sms->normalizePhone($phone);
        $code = preg_replace('/\D+/', '', $code);
        if ($normalized === null || strlen((string) $code) !== 6) {
            return null;
        }

        return DB::transaction(function () use ($normalized, $code) {
            $otp = DB::table('rental_portal_otps')->where('phone', $normalized)->whereNull('consumed_at')
                ->where('expires_at', '>', now())->orderByDesc('id')->lockForUpdate()->first();

            if (! $otp || $otp->attempts >= (int) config('cpms.portal.otp_max_attempts', 5)) {
                return null;
            }
            DB::table('rental_portal_otps')->where('id', $otp->id)->increment('attempts');

            if (! hash_equals($otp->code_hash, $this->hash($code))) {
                return null;
            }
            DB::table('rental_portal_otps')->where('id', $otp->id)->update(['consumed_at' => now()]);

            return Tenant::find($otp->tenant_id);
        });
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
