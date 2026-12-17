<?php

namespace Modules\Core\Services\Sms;

interface SmsGateway
{
    /** Short name stored with every message (log, http ...). */
    public function name(): string;

    /**
     * Send one SMS. $to is already in international form without "+" (e.g. 8801712345678).
     *
     * @return string|null the gateway's own reference for the message, if it gave one
     *
     * @throws \RuntimeException when the gateway refuses or cannot be reached
     */
    public function send(string $to, string $body): ?string;
}
