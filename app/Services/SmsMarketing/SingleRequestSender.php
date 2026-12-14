<?php

namespace App\Services\SmsMarketing;

use Illuminate\Support\Facades\Http;

/** Same SMSOffice account/API; no retries and no changes to the transactional sender. */
class SingleRequestSender
{
    public function ready(): bool
    {
        $url = parse_url((string) config('smsoffice.url'));

        return (bool) config('smsoffice.enabled') && filled(config('smsoffice.api_key'))
            && filled(config('smsoffice.sender')) && blank(config('smsoffice.redirect_to'))
            && is_array($url) && ($url['scheme'] ?? null) === 'https'
            && in_array($url['host'] ?? null, ['smsoffice.ge', 'www.smsoffice.ge'], true)
            && ($url['path'] ?? null) === '/api/v2/send/'
            && ! isset($url['query']) && ! isset($url['fragment'])
            && (! isset($url['port']) || $url['port'] === 443) && ! isset($url['user']) && ! isset($url['pass']);
    }

    public function send(string $phone, string $text, string $reference): array
    {
        if (! $this->ready() || preg_match('/\A\+9955[0-9]{8}\z/D', $phone) !== 1) {
            return ['state' => 'suppressed', 'http_status' => null, 'provider_code' => null];
        }
        try {
            $response = Http::asForm()->timeout(max(1, min(30, (int) config('smsoffice.timeout', 10))))
                ->withoutRedirecting()->post((string) config('smsoffice.url'), [
                    'key' => config('smsoffice.api_key'), 'destination' => substr($phone, 1),
                    'sender' => config('smsoffice.sender'), 'content' => $text, 'reference' => $reference,
                ]);
            $body = $response->json();
            $success = is_array($body) ? ($body['Success'] ?? $body['success'] ?? null) : null;
            $code = is_array($body) ? ($body['ErrorCode'] ?? $body['errorCode'] ?? null) : null;
            $code = is_int($code) ? $code : null;
            $state = $response->successful() && $success === true && $code === 0 ? 'accepted'
                : ($success === false ? 'rejected' : 'unknown');

            return ['state' => $state, 'http_status' => $response->status(), 'provider_code' => $code];
        } catch (\Throwable) {
            // A timeout may have been accepted remotely. Never retry it automatically.
            return ['state' => 'unknown', 'http_status' => null, 'provider_code' => null];
        }
    }
}
