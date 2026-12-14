<?php

use App\Http\Controllers\SmsMarketingConsentController;
use App\Http\Middleware\TrackPageView;
use Illuminate\Support\Facades\Route;

// Included by routes/web.php: browser-session CSRF protection remains enabled.
Route::get('/sms/marketing/unsubscribe/{token}', [SmsMarketingConsentController::class, 'show'])
    ->where('token', '[a-f0-9]{64}')->withoutMiddleware([TrackPageView::class])->middleware('throttle:30,1')->name('sms-marketing.unsubscribe');
Route::post('/sms/marketing/unsubscribe/{token}', [SmsMarketingConsentController::class, 'withdraw'])
    ->where('token', '[a-f0-9]{64}')->withoutMiddleware([TrackPageView::class])->middleware('throttle:10,1')->name('sms-marketing.unsubscribe.confirm');

require __DIR__.'/sms-marketing-test.php';

require __DIR__.'/sms-marketing-admin.php';

require __DIR__.'/sms-marketing-campaigns.php';

require __DIR__.'/sms-marketing-compose-test.php';
