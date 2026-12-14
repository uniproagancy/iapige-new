@php
    $salesChatOn = auth()->user()?->can('admin') && app(\App\Services\SalesChat\SalesChatSettings::class)->enabled();
    $salesChatOwner = auth()->user()?->can('owner');
    $salesChatUnread = $salesChatOn ? \App\Models\SalesChatConversation::inInbox()->unreadFor()->count() : 0;
@endphp

{{-- an operator with the chat switched off would get an empty dropdown --}}
@if ($salesChatOn || $salesChatOwner)
    <li class="dropdown nav-item {{ $on('admin.sales-chat.*') }}" data-menu="dropdown">
        <a class="dropdown-toggle nav-link d-flex align-items-center" href="#" data-bs-toggle="dropdown">
            {!! $icon('phone') !!}<span>{{ __('sales_chat_admin.title') }}</span>
            {{-- first [data-sales-chat-unread] in the page: the inbox keeps this one live --}}
            <span class="badge rounded-pill badge-light-warning ms-50{{ $salesChatUnread ? '' : ' d-none' }}" data-sales-chat-unread>{{ $salesChatUnread }}</span>
        </a>
        <ul class="dropdown-menu">
            @if ($salesChatOn)
                <li>
                    <a class="dropdown-item d-flex align-items-center" href="{{ route('admin.sales-chat.index') }}">
                        {!! $icon('phone') !!}<span>{{ __('sales_chat_admin.title') }}</span>
                    </a>
                </li>
            @endif
            @if ($salesChatOwner)
                <li>
                    <a class="dropdown-item d-flex align-items-center" href="{{ route('admin.sales-chat.setup.show') }}">
                        {!! $icon('settings') !!}<span>{{ __(app(\App\Services\SalesChat\SalesChatSettings::class)->enabled() ? 'sales_chat_setup.title' : 'sales_chat_setup.activate') }}</span>
                    </a>
                </li>
            @endif
        </ul>
    </li>
@endif
