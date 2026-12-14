<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>IAPI.GE — {{ __('sms_campaigns.test_unsubscribe.title') }}</title>
    <style>body{margin:0;padding:32px 16px;background:#f6f7f9;color:#20252d;font:16px/1.6 system-ui,sans-serif}main{max-width:520px;margin:48px auto;padding:28px;background:white;border-radius:16px;box-shadow:0 8px 32px #20252d12}h1{font-size:24px}button{background:#ed6505;color:white;border:0;border-radius:8px;padding:12px 18px;font:inherit;cursor:pointer}</style>
</head>
<body><main>
    <strong>IAPI.GE</strong><h1>{{ __('sms_campaigns.test_unsubscribe.title') }}</h1>
    @if(!$validToken)
        <p>{{ __('sms_campaigns.test_unsubscribe.invalid') }}</p>
    @elseif($alreadyRevoked)
        <p>{{ __('sms_campaigns.test_unsubscribe.done') }}</p>
    @else
        <p>{{ __('sms_campaigns.test_unsubscribe.prompt') }}</p>
        <form method="POST" action="{{ route($confirmRoute ?? 'sms-marketing.preview.unsubscribe.confirm', ['token' => $token]) }}">
            @csrf
            <button type="submit">{{ __('sms_campaigns.test_unsubscribe.confirm') }}</button>
        </form>
    @endif
</main></body></html>
