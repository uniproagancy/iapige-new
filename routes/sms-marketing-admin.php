<?php

use App\Http\Controllers\Admin\SmsMarketingConsentIndexController;
use App\Http\Middleware\PrivateSmsCampaign;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->get('/admin/sms-consents', [SmsMarketingConsentIndexController::class, 'index'])
    ->withoutMiddleware([\App\Http\Middleware\TrackPageView::class])
    ->name('admin.sms-consents');

Route::middleware([PrivateSmsCampaign::class, 'auth', 'can:owner'])->post('/admin/sms-consents/{id}/owner-renewal', [SmsMarketingConsentIndexController::class, 'ownerRenewal'])
    ->whereNumber('id')->middleware('throttle:5,1,sms-owner-renewal')
    ->withoutMiddleware([\App\Http\Middleware\TrackPageView::class])
    ->name('admin.sms-consents.owner-renewal');
