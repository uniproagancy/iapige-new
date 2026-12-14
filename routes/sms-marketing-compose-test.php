<?php

use App\Http\Controllers\Admin\SmsMarketingComposeTestController;
use App\Http\Middleware\PrivateSmsCampaign;
use App\Http\Middleware\TrackPageView;
use Illuminate\Support\Facades\Route;

Route::middleware([PrivateSmsCampaign::class, 'auth', 'can:owner'])->withoutMiddleware([TrackPageView::class])
    ->prefix('admin/sms-campaigns/test')->name('admin.sms-compose-tests')->group(function (): void {
        Route::get('/', [SmsMarketingComposeTestController::class, 'create'])->name('');
        Route::post('/draft', [SmsMarketingComposeTestController::class, 'draft'])
            ->middleware('throttle:20,1,sms-compose-draft')->name('.draft');
        Route::post('/', [SmsMarketingComposeTestController::class, 'send'])
            ->middleware('throttle:5,1,sms-compose-send')->name('.send');
    });

Route::middleware([PrivateSmsCampaign::class])->withoutMiddleware([TrackPageView::class])->group(function (): void {
    Route::get('/sms/marketing/compose-unsubscribe/{token}', [SmsMarketingComposeTestController::class, 'unsubscribe'])
        ->where('token', '[a-f0-9]{64}')->middleware('throttle:30,1,sms-compose-withdraw-view')->name('sms-marketing.compose.unsubscribe');
    Route::post('/sms/marketing/compose-unsubscribe/{token}', [SmsMarketingComposeTestController::class, 'withdraw'])
        ->where('token', '[a-f0-9]{64}')->middleware('throttle:10,1,sms-compose-withdraw-action')->name('sms-marketing.compose.unsubscribe.confirm');
});
