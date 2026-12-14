<?php

namespace App\Http\Controllers;

use App\Services\SmsMarketing\PreviewTest;
use Illuminate\Http\Response;

class SmsMarketingPreviewTestController extends Controller
{
    public function show(string $token, PreviewTest $tests): Response
    {
        return $this->page($token, $tests);
    }

    public function withdraw(string $token, PreviewTest $tests): Response
    {
        $tests->withdraw($token);

        return $this->page($token, $tests);
    }

    private function page(string $token, PreviewTest $tests): Response
    {
        app()->setLocale('ka');
        $status = $tests->tokenStatus($token);

        return response()->view('sms-marketing.preview-unsubscribe', ['token' => $token,
            'validToken' => $status !== null, 'alreadyRevoked' => $status['alreadyRevoked'] ?? false])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
