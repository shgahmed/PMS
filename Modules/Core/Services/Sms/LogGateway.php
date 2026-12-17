<?php

namespace Modules\Core\Services\Sms;

use Illuminate\Support\Facades\Log;

/** Development gateway: nothing leaves the server, the text is written to the application log. */
class LogGateway implements SmsGateway
{
    public function name(): string
    {
        return 'log';
    }

    public function send(string $to, string $body): ?string
    {
        Log::info("[SMS to {$to}] {$body}");

        return null;
    }
}
