<?php

use App\Http\Controllers\Admin\SmsMarketingCampaignController;
use App\Http\Controllers\SmsMarketingPreviewTestController;
use App\Http\Middleware\PrivateSmsCampaign;
use App\Http\Middleware\TrackPageView;
use Illuminate\Support\Facades\Route;

// Include from the existing web routes. CSRF stays enabled on every mutation.
Route::middleware([PrivateSmsCampaign::class, 'auth', 'can:owner'])->withoutMiddleware([TrackPageView::class])->prefix('admin/sms-campaigns')->name('admin.sms-campaigns')->group(function (): void {
    Route::get('/', [SmsMarketingCampaignController::class, 'index'])->name('');
    Route::get('/create', [SmsMarketingCampaignController::class, 'create'])->name('.create');
    Route::post('/preview', [SmsMarketingCampaignController::class, 'preview'])->middleware('throttle:20,1,sms-campaign-preview')->name('.preview');
    Route::get('/{campaign}', [SmsMarketingCampaignController::class, 'show'])->whereNumber('campaign')->name('.show');
    Route::post('/{campaign}/confirm', [SmsMarketingCampaignController::class, 'confirm'])->whereNumber('campaign')->middleware('throttle:10,1,sms-campaign-confirm')->name('.confirm');
    Route::post('/{campaign}/process', [SmsMarketingCampaignController::class, 'process'])->whereNumber('campaign')->middleware('throttle:300,1,sms-campaign-process')->name('.process');
    Route::post('/{campaign}/test', [SmsMarketingCampaignController::class, 'test'])->whereNumber('campaign')->middleware('throttle:5,1,sms-campaign-test')->name('.test');
});

Route::middleware([PrivateSmsCampaign::class])->withoutMiddleware([TrackPageView::class])->group(function (): void {
    Route::get('/sms/marketing/preview-unsubscribe/{token}', [SmsMarketingPreviewTestController::class, 'show'])
        ->where('token', '[a-f0-9]{64}')->middleware('throttle:30,1,sms-preview-withdraw-view')->name('sms-marketing.preview.unsubscribe');
    Route::post('/sms/marketing/preview-unsubscribe/{token}', [SmsMarketingPreviewTestController::class, 'withdraw'])
        ->where('token', '[a-f0-9]{64}')->middleware('throttle:10,1,sms-preview-withdraw-action')->name('sms-marketing.preview.unsubscribe.confirm');
});
