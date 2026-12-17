<?php

namespace Modules\Core\Services\Sms;

use Illuminate\Support\Facades\Http;

/**
 * A generic form-POST gateway, which is how most local (Bangladesh) bulk-SMS providers work.
 * The URL, key and the four field names come from config('cpms.sms.http'); any 2xx answer counts as sent.
 */
class HttpGateway implements SmsGateway
{
    /** @param array{url: ?string, api_key: ?string, sender: ?string, fields: array<string, string>} $config */
    public function __construct(private readonly array $config) {}

    public function name(): string
    {
        return 'http';
    }

    public function send(string $to, string $body): ?string
    {
        if (empty($this->config['url'])) {
            throw new \RuntimeException('SMS_HTTP_URL is not set.');
        }
        $f = $this->config['fields'];

        $response = Http::asForm()->timeout(15)->post($this->config['url'], array_filter([
            $f['api_key'] => $this->config['api_key'],
            $f['sender'] => $this->config['sender'],
            $f['to'] => $to,
            $f['message'] => $body,
        ], fn ($v) => $v !== null && $v !== ''));

        if (! $response->successful()) {
            throw new \RuntimeException('Gateway answered HTTP '.$response->status().': '.mb_substr(trim($response->body()), 0, 150));
        }

        return mb_substr(trim($response->body()), 0, 100) ?: null;
    }
}
