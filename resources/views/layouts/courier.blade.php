<!DOCTYPE html>
<html class="light-layout" lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-layout="light-layout">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ ($title ?? __('delivery.title')).' — IAPI.GE' }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    @vite(['resources/dashboard/admin.css', 'resources/dashboard/admin.js'])
    @livewireStyles
    @stack('styles')
    <style>
        body.courier-layout{margin:0;background:#fff;min-height:100vh;color:#000;color-scheme:light}
        .courier-nav{background:#fff;border-bottom:1px solid #cbd2dc;padding:16px 20px}
        .courier-nav-inner{max-width:1400px;margin:auto;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}
        .courier-brand{font-size:22px;font-weight:700;color:#ff7900!important;letter-spacing:.03em}
        .courier-nav-links{display:flex;align-items:center;gap:16px;flex-wrap:wrap}
        .courier-main{max-width:1400px;margin:0 auto;padding:24px 18px 48px}
        /* Courier and courier preview only: the staff delivery board keeps its own theme. */
        body.courier-layout *,body.courier-layout *::before,body.courier-layout *::after,
        body.courier-layout .delivery-board *,body.courier-layout .delivery-board *::before,body.courier-layout .delivery-board *::after{color:#000!important}
        body.courier-layout input::placeholder,body.courier-layout textarea::placeholder{color:#000!important;opacity:1}
        body.courier-layout .delivery-board{--delivery-border:#cbd2dc;--delivery-muted:#000;background:#fff}
        body.courier-layout .delivery-board .db-toolbar,body.courier-layout .delivery-board .db-order,
        body.courier-layout .delivery-board .db-empty,body.courier-layout .delivery-board .db-cash-summary,
        body.courier-layout .delivery-board .db-modal .modal-content,body.courier-layout .delivery-board .db-edit-item{background:#fff}
        body.courier-layout .delivery-board .db-order.is-picked-up{background:#eef5ff}
        body.courier-layout .delivery-board .db-order.is-delivered{background:#ecf9f0}
        body.courier-layout .delivery-board .db-order.is-cancelled{background:#fff0f0}
        body.courier-layout .delivery-board .db-order.is-held{background:#f6effc}
        body.courier-layout .delivery-board .db-order-top,body.courier-layout .delivery-board .db-order-footer,
        body.courier-layout .delivery-board .db-pickup,body.courier-layout .delivery-board .db-settlement{background:#f8fafc;border-color:#dce2e9}
        body.courier-layout .delivery-board .db-products,body.courier-layout .delivery-board .db-product+.db-product,
        body.courier-layout .delivery-board .db-assignees,body.courier-layout .delivery-board .db-total,
        body.courier-layout .delivery-board .db-breakdown{border-color:#dce2e9}
        body.courier-layout .delivery-board .db-tab{background:#fff}
        body.courier-layout .delivery-board .db-tab.is-selected{background:#fff0df}
        body.courier-layout .delivery-board .db-tab-held.is-selected{background:#f1e6fb}
        body.courier-layout .delivery-board .db-tab-region.is-selected{background:#e4f6eb}
        body.courier-layout .delivery-board .db-tab span{background:#e8edf3}
        body.courier-layout .delivery-board .db-status-active,body.courier-layout .delivery-board .db-ordinal{background:#ffecd5}
        body.courier-layout .delivery-board .db-status-picked_up{background:#e2efff}
        body.courier-layout .delivery-board .db-status-delivered{background:#dff5e6}
        body.courier-layout .delivery-board .db-status-cancelled{background:#ffe2e3}
        body.courier-layout .delivery-board .db-status-held,body.courier-layout .delivery-board .db-order.is-held .db-ordinal,
        body.courier-layout .delivery-board .db-held-notice{background:#f0e4fb}
        body.courier-layout .delivery-board .db-warning{background:#fff1d9;border-color:#e8b267}
        body.courier-layout .delivery-board .db-note{background:#fff5e9}
        body.courier-layout .delivery-board .db-phone{background:#fff6eb;border-color:#e7ba83}
        body.courier-layout .form-control,body.courier-layout .form-select{background-color:#fff;border-color:#aeb8c5;color-scheme:light}
        body.courier-layout .form-control:disabled,body.courier-layout .form-select:disabled{background-color:#edf1f5}
        body.courier-layout .btn-outline-secondary{border-color:#8895a5}
        body.courier-layout .btn-outline-secondary:hover{background:#e8edf3}
        body.courier-layout :focus-visible{outline:2px solid #000;outline-offset:2px}
        body.courier-layout .toast,body.courier-layout .tooltip-inner,body.courier-layout .popover{background:#fff!important;border:1px solid #aeb8c5}
        body.courier-layout .toast{border-left-width:5px}
        body.courier-layout .toast-success{border-left-color:#28c76f}
        body.courier-layout .toast-error{border-left-color:#ea5455}
        body.courier-layout .toast-warning{border-left-color:#ff9f43}
        body.courier-layout .toast-info{border-left-color:#4d9dff}
        body.courier-layout .toast-close-button{text-shadow:none}
        @media(max-width:575px){.courier-nav{padding:14px 16px}.courier-nav-links{gap:12px}.courier-nav-name{display:none}.courier-main{padding:18px 12px 32px}}
    </style>
</head>
<body class="courier-layout">
<header class="courier-nav">
    <div class="courier-nav-inner">
        <a class="courier-brand" href="{{ route(($courierPreview ?? false) ? 'admin.deliveries.courier-preview' : 'courier.deliveries') }}">IAPI.GE</a>
        <nav class="courier-nav-links" aria-label="{{ __('delivery.courier_portal') }}">
            <span class="courier-nav-name text-muted">{{ auth()->user()->name }}</span>
            <a href="{{ route(($courierPreview ?? false) ? 'admin.deliveries.courier-preview' : 'courier.deliveries') }}">{{ __('delivery.title') }}</a>
            @if($courierPreview ?? false)
                <a href="{{ route('admin.deliveries') }}">{{ __('delivery.back_to_deliveries') }}</a>
            @endif
            <a href="{{ route('account') }}">{{ __('delivery.account') }}</a>
            <form action="{{ route('logout') }}" method="POST" class="m-0">
                @csrf
                <button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('delivery.logout') }}</button>
            </form>
        </nav>
    </div>
</header>
<main class="courier-main">
    {{ $slot }}
</main>
@livewireScripts
@stack('scripts')
<script>
    window.IAPI_ADMIN = @json(['yes' => __('admin.yes'), 'cancel' => __('admin.cancel')]);
</script>
</body>
</html>
