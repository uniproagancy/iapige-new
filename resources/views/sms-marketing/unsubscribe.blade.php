<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('sms_marketing.unsubscribe_title') }} — IAPI.GE</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#f8faf9;color:#1b3029;font:16px/1.6 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}main{max-width:580px;margin:8vh auto;padding:0 20px}.brand{display:inline-block;margin-bottom:22px;color:#174a35;font-size:22px;font-weight:800;text-decoration:none}.card{background:#fff;padding:28px;border:1px solid #dfe7e1;border-radius:16px}h1{margin:0 0 16px;font-size:24px;line-height:1.4}p{margin:0 0 18px}.status{padding:14px 16px;border-radius:10px;background:#e9f6ee;color:#174a35}.invalid{background:#fff1e6;color:#783b12}button{width:100%;min-height:46px;border:0;border-radius:10px;padding:12px 18px;background:#b54800;color:#fff;font:inherit;font-weight:700;cursor:pointer}a{color:#174a35}a:focus-visible,button:focus-visible{outline:3px solid #ffb77f;outline-offset:4px}.help{margin-top:20px;font-size:14px}.home{display:inline-block;margin-top:16px}@media(max-width:440px){main{margin:5vh auto;padding:0 14px}.card{padding:22px 18px}h1{font-size:22px}}
    </style>
</head>
<body>
    <main>
        <a class="brand" href="{{ url('/') }}">IAPI.GE</a>
        <section class="card" aria-labelledby="sms-unsubscribe-title">
            <h1 id="sms-unsubscribe-title">{{ __('sms_marketing.unsubscribe_title') }}</h1>
            @if(!$validToken)
                <p class="status invalid" role="status">{{ __('sms_marketing.invalid_link') }}</p>
            @elseif($alreadyRevoked)
                <p class="status" role="status">{{ __('sms_marketing.unsubscribed') }}</p>
            @else
                <p>{{ __('sms_marketing.unsubscribe_intro') }}</p>
                <form method="POST" action="{{ route('sms-marketing.unsubscribe.confirm', ['token' => $token]) }}">
                    @csrf
                    <button type="submit">{{ __('sms_marketing.unsubscribe_confirm') }}</button>
                </form>
            @endif
            <p class="help">{{ __('sms_marketing.order_unchanged') }}<br>
                {{ __('sms_marketing.contact_support') }}: <a href="mailto:info@iapi.ge">info@iapi.ge</a>
            </p>
        </section>
        <a class="home" href="{{ url('/') }}">{{ __('sms_marketing.home') }}</a>
    </main>
</body>
</html>
