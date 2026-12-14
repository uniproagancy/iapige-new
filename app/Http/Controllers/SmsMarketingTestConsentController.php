<?php

namespace App\Http\Controllers;

use App\Services\SmsMarketing\ManualTest;
use Illuminate\Http\Response;

class SmsMarketingTestConsentController extends Controller
{
    public function show(string $token, ManualTest $tests): Response
    {
        return $this->page($token, $tests);
    }

    public function withdraw(string $token, ManualTest $tests): Response
    {
        $tests->withdrawOwnerToken($token);

        return $this->page($token, $tests);
    }

    private function page(string $token, ManualTest $tests): Response
    {
        $status = $tests->ownerTokenStatus($token);
        app()->setLocale(in_array($status['locale'] ?? null, ['ka', 'en'], true) ? $status['locale'] : 'ka');

        return response()->view('sms-marketing.test-unsubscribe', ['token' => $token,
            'validToken' => $status !== null, 'alreadyRevoked' => $status['alreadyRevoked'] ?? false])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
