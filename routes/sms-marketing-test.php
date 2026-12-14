<?php

use App\Http\Controllers\SmsMarketingTestConsentController;
use App\Http\Middleware\TrackPageView;
use Illuminate\Support\Facades\Route;

Route::get('/sms/marketing/test-unsubscribe/{token}', [SmsMarketingTestConsentController::class, 'show'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:30,1')->withoutMiddleware([TrackPageView::class])
    ->name('sms-marketing.test.unsubscribe');
Route::post('/sms/marketing/test-unsubscribe/{token}', [SmsMarketingTestConsentController::class, 'withdraw'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:10,1')->withoutMiddleware([TrackPageView::class])
    ->name('sms-marketing.test.unsubscribe.confirm');
