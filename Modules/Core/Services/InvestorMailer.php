<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Mail\InvestorStatementMail;
use Modules\Core\Models\Investor;
use Modules\Core\Models\InvestorMail;
use Throwable;

/** Mails the monthly statement, once per investor and month. */
class InvestorMailer
{
    public const SENT = 'sent';

    public const ALREADY = 'already';

    public const NO_EMAIL = 'no_email';

    public const NOTHING = 'nothing';

    public const FAILED = 'failed';

    public function __construct(private readonly InvestorService $investors) {}

    /** @return string one of the constants above */
    public function send(Investor $investor, Carbon $month, bool $force = false): string
    {
        $period = $month->format('Y-m');

        if (! $investor->email) {
            return self::NO_EMAIL;
        }
        if (! $force && InvestorMail::query()->where('investor_id', $investor->id)->where('period', $period)->exists()) {
            return self::ALREADY;
        }

        [$from, $to] = $this->investors->period($month->year, $month->month);
        $statement = $this->investors->statement($investor, $from, $to);
        if ($statement['buildings'] === []) {
            return self::NOTHING;
        }

        $language = (string) config('cpms.sms.locale', 'bn');
        $link = $investor->user_id ? route('core.myinvestments', ['year' => $month->year, 'month' => $month->month]) : null;

        try {
            Mail::to($investor->email)->send(new InvestorStatementMail($investor, $statement, $period, $language, $link));
        } catch (Throwable $e) {
            report($e);

            return self::FAILED;
        }

        InvestorMail::query()->updateOrCreate(['investor_id' => $investor->id, 'period' => $period], ['sent_to' => $investor->email, 'sent_at' => now()]);

        return self::SENT;
    }
}