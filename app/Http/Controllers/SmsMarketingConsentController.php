<?php

namespace App\Http\Controllers;

use App\Services\SmsMarketingConsent;
use Illuminate\Http\Response;

class SmsMarketingConsentController extends Controller
{
    public function show(string $token, SmsMarketingConsent $consents): Response
    {
        return $this->page($token, $consents);
    }

    public function withdraw(string $token, SmsMarketingConsent $consents): Response
    {
        $consents->withdraw($token);

        return $this->page($token, $consents);
    }

    private function page(string $token, SmsMarketingConsent $consents): Response
    {
        $status = $consents->tokenStatus($token);
        app()->setLocale($status['locale'] ?? 'ka');

        return response()->view('sms-marketing.unsubscribe', ['token' => $token,
            'validToken' => $status !== null, 'alreadyRevoked' => $status['alreadyRevoked'] ?? false])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
