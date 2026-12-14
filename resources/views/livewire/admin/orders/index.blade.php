@php
    $icon = function (string $name, string $class = '') {
        $paths = [
            'search'  => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'x'       => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'arrow'   => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
            'eye'     => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
            'phone'   => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/>',
            'cart'    => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>',
            'money'   => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
            'pin'     => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
            'undo'    => '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>',
            'link'    => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'refresh' => '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>',
            'check'   => '<polyline points="20 6 9 17 4 12"/>',
            'trash'   => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
            'file'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        ];

        return '<svg class="adm-ico '.$class.'" width="14" height="14" viewBox="0 0 24 24" fill="none"'
            .' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"'
            .' aria-hidden="true">'.($paths[$name] ?? '').'</svg>';
    };

    $tone = [
        'new'       => 'primary',
        'viewed'    => 'warning',
        'completed' => 'success',
        'cancelled' => 'secondary',
        'noanswer' => 'danger',
    ];
    $customStatusTones = ['calllater', 'selecting', 'link_sent', 'installment_submitted', 'awaiting_transfer'];

    /* only the states an operator still has to act on are tinted */
    $rowTint = [
        'new'    => 'adm-row-new',
        'viewed' => 'adm-row-viewed',
    ];
@endphp

<div class="orders-board" @if (in_array($status, ['', \App\Models\Order::NEW, \App\Models\Order::VIEWED], true) || \App\Services\OrderFollowup::isFollowup($status) || $chatLeads !== null) wire:poll.30s.visible @endif>
    <style>
        .orders-board .adm-held-tab{color:#d48bff;border:1px solid #b369db;background:transparent}
        .orders-board .adm-held-tab:hover,.orders-board .adm-held-tab.is-selected{color:#f2ddff;background:#b369db30}
        .orders-board .adm-held-badge{color:#d48bff;background:#b369db26;border:1px solid #b369db66}
        .orders-board .adm-row-held>td:first-child{border-left:3px solid #b369db}
        .orders-board [data-order-status="calllater"] { --order-status-rgb: 255, 173, 145; }
        .orders-board [data-order-status="selecting"] { --order-status-rgb: 101, 216, 226; }
        .orders-board [data-order-status="link_sent"] { --order-status-rgb: 111, 182, 255; }
        .orders-board [data-order-status="installment_submitted"] { --order-status-rgb: 215, 172, 255; }
        .orders-board [data-order-status="awaiting_transfer"] { --order-status-rgb: 244, 218, 126; }
        .orders-board .adm-order-status-badge {
            color: rgb(var(--order-status-rgb));
            background-color: rgba(var(--order-status-rgb), .14);
        }
        .orders-board .adm-order-status-tab {
            color: rgb(var(--order-status-rgb));
            border-color: rgba(var(--order-status-rgb), .65);
            background-color: transparent;
        }
        .orders-board .adm-order-status-tab:is(:hover, :focus-visible, [aria-pressed="true"]) {
            color: rgb(var(--order-status-rgb));
            background-color: rgba(var(--order-status-rgb), .21);
        }
    </style>
    @error('paymentBank') <div class="alert alert-danger p-1" role="alert">{{ $message }}</div> @enderror
    @error('transferPayment') <div class="alert alert-danger p-1" role="alert">{{ $message }}</div> @enderror
    @error('cashApproval') <div class="alert alert-danger p-1" role="alert">{{ $message }}</div> @enderror
    @error('deliveryRoute') <div class="alert alert-danger p-1" role="alert">{{ $message }}</div> @enderror
    @if (app(\App\Services\SalesChat\SalesChatSettings::class)->enabled())
        <div class="d-flex flex-wrap gap-1 mb-2">
            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.sales-chat.index') }}">
                {{ __('sales_chat_admin.inbox') }}
            </a>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.sales-chat.leads') }}">
                {{ __('sales_chat_admin.leads') }}
            </a>
        </div>
    @endif
    <div class="d-flex flex-wrap gap-1 mb-2">
        <button type="button"
                @class(['btn btn-sm',
                    'btn-dark' => $status === '',
                    'btn-outline-dark' => $status !== ''])
                wire:click="$set('status', '')"
                aria-pressed="{{ $status === '' ? 'true' : 'false' }}">
            {{ __('admin.all') }}
            <span class="badge bg-white text-dark ms-50">{{ $allCount }}</span>
            @if (array_sum($chatLeadCounts))
                <span class="badge badge-light-info ms-25" title="{{ __('sales_chat_admin.leads') }}">{{ __('sales_chat_admin.lead_badge') }} {{ array_sum($chatLeadCounts) }}</span>
            @endif
        </button>

        @foreach ($statuses as $key => $label)
            @continue (! (($counts[$key] ?? 0) || ($chatLeadCounts[$key] ?? 0)))
            @continue (in_array($key, \App\Livewire\Admin\Orders\Index::ARCHIVED, true) && $status !== $key)
            {{-- cancelled has a chip of its own below --}}
            @continue ($key === 'cancelled')
            @continue ($key === 'held')
            @php($customTone = in_array($key, $customStatusTones, true))
            <button type="button"
                    @class(['btn btn-sm',
                        'adm-order-status-tab' => $customTone,
                        'btn-'.($tone[$key] ?? 'secondary') => ! $customTone && $status === $key,
                        'btn-outline-'.($tone[$key] ?? 'secondary') => ! $customTone && $status !== $key])
                    data-order-status="{{ $key }}" aria-pressed="{{ $status === $key ? 'true' : 'false' }}"
                    wire:click="$set('status', '{{ $status === $key ? '' : $key }}')">
                {{ $label }}
                <span class="badge bg-white text-dark ms-50">{{ $counts[$key] ?? 0 }}</span>
                @if ($chatLeadCounts[$key] ?? 0)
                    <span class="badge badge-light-info ms-25" title="{{ __('sales_chat_admin.leads') }}">{{ __('sales_chat_admin.lead_badge') }} {{ $chatLeadCounts[$key] }}</span>
                @endif
            </button>
        @endforeach

        <button type="button"
                @class(['btn btn-sm adm-held-tab', 'is-selected' => $status === 'held'])
                wire:click="$set('status', '{{ $status === 'held' ? '' : 'held' }}')"
                aria-pressed="{{ $status === 'held' ? 'true' : 'false' }}">
            {{ __('delivery.held') }}
            <span class="badge bg-white text-dark ms-50">{{ $counts['held'] ?? 0 }}</span>
        </button>

        {{-- large cash-on-delivery orders the owner has not said yes to --}}
        @if ($approvalCount || $status === 'approval')
            <button type="button"
                    @class(['btn btn-sm',
                        'btn-warning' => $status === 'approval',
                        'btn-outline-warning' => $status !== 'approval'])
                    wire:click="$set('status', '{{ $status === 'approval' ? '' : 'approval' }}')"
                    aria-pressed="{{ $status === 'approval' ? 'true' : 'false' }}">
                {{ __('admin.cash_approval_chip') }}
                <span class="badge bg-white text-dark ms-50">{{ $approvalCount }}</span>
            </button>
        @endif

        {{-- what is finished, each on its own chip and out of the day's list --}}
        @if ($done)
            <button type="button"
                    @class(['btn btn-sm',
                        'btn-success' => $status === 'done',
                        'btn-outline-success' => $status !== 'done'])
                    wire:click="$set('status', '{{ $status === 'done' ? '' : 'done' }}')">
                {{ __('admin.order_done_paid') }}
                <span class="badge bg-white text-dark ms-50">{{ $done }}</span>
            </button>
        @endif

        @if (($counts['cancelled'] ?? 0) || ($chatLeadCounts['cancelled'] ?? 0))
            <button type="button"
                    @class(['btn btn-sm',
                        'btn-secondary' => $status === 'cancelled',
                        'btn-outline-secondary' => $status !== 'cancelled'])
                    wire:click="$set('status', '{{ $status === 'cancelled' ? '' : 'cancelled' }}')">
                {{ $statuses['cancelled'] }}
                <span class="badge bg-white text-dark ms-50">{{ $counts['cancelled'] ?? 0 }}</span>
                @if ($chatLeadCounts['cancelled'] ?? 0)
                    <span class="badge badge-light-info ms-25" title="{{ __('sales_chat_admin.leads') }}">{{ __('sales_chat_admin.lead_badge') }} {{ $chatLeadCounts['cancelled'] }}</span>
                @endif
            </button>
        @endif
        @if ($chatLeadCounts['closed'] ?? 0)
            <button type="button" @class(['btn btn-sm', 'btn-secondary' => $status === 'closed', 'btn-outline-secondary' => $status !== 'closed'])
                    wire:click="$set('status', '{{ $status === 'closed' ? '' : 'closed' }}')" aria-pressed="{{ $status === 'closed' ? 'true' : 'false' }}">
                {{ __('sales_chat_admin.leads') }} · {{ __('sales_chat_admin.states.closed') }}
                <span class="badge badge-light-info ms-50">{{ $chatLeadCounts['closed'] }}</span>
            </button>
        @endif
    </div>

    @if ($selected)
        <div class="card border-primary">
            <div class="card-body py-1 d-flex flex-wrap align-items-center gap-1">
                <span class="fw-bolder">{{ __('admin.n_selected', ['count' => count($selected)]) }}</span>

                <button type="button" class="btn btn-sm btn-primary" wire:click="bulkAdvance">
                    {!! $icon('arrow', 'me-25') !!}{{ __('order_lead.complete_selected') }}
                </button>

                <button type="button" class="btn btn-sm btn-icon btn-outline-secondary ms-auto"
                        wire:click="$set('selected', [])"
                        title="{{ __('admin.reset') }}">
                    {!! $icon('x') !!}
                </button>
            </div>
        </div>
    @endif

    <x-admin.list-card :title="__('admin.orders')" :count="$totals['orders']">
        <x-slot:actions>
            {{-- an invoice for a sale with no order behind it --}}
            <a class="btn btn-outline-primary" href="{{ route('admin.invoices.create') }}" wire:navigate>
                {{ __('admin.invoice_free_button') }}
            </a>
            <a class="btn btn-primary" href="{{ route('admin.orders.create') }}" wire:navigate>
                {!! $icon('cart', 'me-25') !!}{{ __('admin.order_create') }}
            </a>
        </x-slot:actions>

        <x-slot:filters>
            <div class="col-lg-4 col-md-6">
                <label class="form-label">{{ __('admin.search') }}</label>
                <div class="input-group input-group-merge">
                    <span class="input-group-text">{!! $icon('search') !!}</span>
                    <input type="text" class="form-control"
                           placeholder="{{ __('admin.search_orders') }}"
                           wire:model.live.debounce.400ms="search">
                </div>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">{{ __('admin.status') }}</label>
                <select class="form-select" wire:model.live="status">
                    <option value="">{{ __('admin.any_state') }}</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach

                    <option value="done">{{ __('admin.order_done_paid') }}</option>
                    @if ($chatLeadCounts['closed'] ?? 0)
                        <option value="closed">{{ __('sales_chat_admin.leads') }} · {{ __('sales_chat_admin.states.closed') }}</option>
                    @endif
                </select>
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label">{{ __('admin.payment') }}</label>
                <select class="form-select" wire:model.live="payment">
                    <option value="">{{ __('admin.any_payment') }}</option>
                    @foreach ($methods as $method)
                        <option value="{{ $method->code }}">{{ $method->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label">{{ __('admin.payment_state') }}</label>
                <select class="form-select" wire:model.live="paid">
                    <option value="">{{ __('admin.any_payment_state') }}</option>
                    <option value="yes">{{ __('admin.paid') }}</option>
                    <option value="no">{{ __('admin.unpaid') }}</option>
                    <optgroup label="{{ __('installment_bank.column') }}">
                        @foreach ($bankStates as $bankState)
                            <option value="bank:{{ $bankState }}">{{ __('installment_bank.summary.'.$bankState) }}</option>
                        @endforeach
                    </optgroup>
                </select>
            </div>

            <div class="col-lg-4 col-md-6">
                <label class="form-label">{{ __('admin.period') }}</label>
                <div class="d-flex align-items-center gap-1">
                    <input type="date" class="form-control" wire:model.live="from">
                    <span class="text-muted">—</span>
                    <input type="date" class="form-control" wire:model.live="to">
                </div>
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label">{{ __('admin.sort_by') }}</label>
                <select class="form-select" wire:model.live="sort">
                    <option value="new">{{ __('admin.sort_new') }}</option>
                    <option value="old">{{ __('admin.sort_old') }}</option>
                    <option value="total-desc">{{ __('admin.sort_total_desc') }}</option>
                    <option value="total-asc">{{ __('admin.sort_total_asc') }}</option>
                </select>
            </div>

            <div class="col-lg-2 col-md-4">
                <label class="form-label">{{ __('admin.per_page') }}</label>
                <select class="form-select" wire:model.live="perPage">
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
            </div>

            @if ($this->hasFilters())
                <div class="col-lg-2 col-md-4 d-flex align-items-end">
                    <button type="button" class="btn btn-outline-secondary w-100" wire:click="resetFilters">
                        {!! $icon('x', 'me-25') !!}{{ __('admin.reset') }}
                    </button>
                </div>
            @endif

            <div class="col-12 d-flex flex-wrap align-items-center gap-2 text-muted small">
                <span class="d-flex align-items-center gap-25">
                    {!! $icon('cart') !!} {{ __('admin.orders_n', ['count' => $totals['orders']]) }}
                </span>
                <span class="d-flex align-items-center gap-25">
                    {!! $icon('money') !!} {{ money($totals['revenue']) }}
                </span>
                @if ($chatLeads !== null)
                    <span class="d-flex align-items-center gap-25 text-info">
                        {!! $icon('phone') !!} {{ __('sales_chat_admin.leads') }}: {{ $chatLeads->total() }}
                    </span>
                @endif
            </div>
        </x-slot:filters>

        @if ($chatLeads !== null && $chatLeads->total() > 0)
            {{-- Real, unconverted chat callbacks: a distinct queue, never actual Orders or financial rows. --}}
            <section class="border rounded-3 m-1 mb-2" aria-label="{{ __('sales_chat_admin.leads') }}" data-chat-lead-queue>
                <div class="px-1 py-75 d-flex flex-wrap align-items-center gap-1 border-bottom">
                    <span class="fw-bolder text-info">{!! $icon('phone', 'me-25') !!} {{ __('sales_chat_admin.leads') }}</span>
                    <span class="badge badge-light-info">{{ $chatLeads->total() }}</span>
                    @if (($chatLeadCounts['new'] ?? 0) > 0)
                        <span class="small text-muted ms-auto">{{ __('sales_chat_admin.lead_waiting_for_call') }}: {{ $chatLeadCounts['new'] }}</span>
                    @endif
                </div>
                <div class="table-responsive">
                    <table class="table table-hover adm-table align-middle mb-0">
                        <thead><tr>
                            <th class="text-nowrap">{{ __('sales_chat_admin.lead_badge') }}</th>
                            <th>{{ __('admin.customer') }}</th>
                            <th>{{ __('sales_chat_admin.lead_context') }}</th>
                            <th>{{ __('admin.order_picked_up_by') }}</th>
                            <th class="text-center">{{ __('admin.status') }}</th>
                            <th class="text-end">{{ __('admin.actions') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($chatLeads as $lead)
                                @php($leadStatus = $lead->workflow_queue_status ?? $lead->workflow_status)
                                @php($leadRequeued = $lead->workflow_status === 'new' && in_array($lead->workflow_requeued_from, ['noanswer', 'calllater'], true))
                                @php($leadUrl = route('admin.sales-chat.leads', ['conversation' => $lead->conversation_id]))
                                @php($leadPhone = preg_replace('/[^0-9+]/', '', (string) $lead->phone))
                                @php($leadCustomTone = in_array($leadStatus, $customStatusTones, true))
                                <tr wire:key="chat-lead-{{ $lead->id }}" data-chat-lead-id="{{ $lead->id }}">
                                    <td class="text-nowrap">
                                        <a class="fw-bolder text-info" href="{{ $leadUrl }}">#LEAD-{{ $lead->id }}</a>
                                        @if ($leadRequeued && $lead->workflow_queue_at)
                                            <small class="d-block text-body" data-chat-requeued-at>{{ __('order_lead.requeued_at', ['time' => \Carbon\CarbonImmutable::parse($lead->workflow_queue_at, config('app.timezone', 'Asia/Tbilisi'))->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) }}</small>
                                            <small class="d-block text-muted">{{ __('order_lead.created_at', ['time' => $lead->created_at?->format('d.m.Y H:i')]) }}</small>
                                        @else
                                            <small class="d-block text-muted">{{ $lead->created_at?->format('d.m.Y H:i') }}</small>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="fw-bolder d-block">{{ trim((string) $lead->name) ?: __('sales_chat.guest') }}</span>
                                        @if ($leadPhone !== '')
                                            <a class="small text-muted" href="tel:{{ $leadPhone }}">{{ $lead->phone }}</a>
                                        @endif
                                    </td>
                                    <td style="min-width:160px;overflow-wrap:anywhere">
                                        {{ trim((string) $lead->product_name) ?: '—' }}
                                        @if (trim((string) $lead->product_sku) !== '')
                                            <small class="text-muted d-block">{{ $lead->product_sku }}</small>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        @if ($lead->workflow_opened_by_name)
                                            <span class="d-block">{{ $lead->workflow_opened_by_name }}</span>
                                            @if ($lead->workflow_opened_at)
                                                <small class="text-muted">{{ \Carbon\CarbonImmutable::parse($lead->workflow_opened_at, config('app.timezone', 'Asia/Tbilisi'))->timezone('Asia/Tbilisi')->format('d.m H:i') }}</small>
                                            @endif
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <span @class(['badge rounded-pill', 'adm-order-status-badge' => $leadCustomTone,
                                                     'badge-light-'.($tone[$leadStatus] ?? 'secondary') => ! $leadCustomTone])
                                              data-order-status="{{ $leadStatus }}">
                                            {{ $leadStatus === 'closed' ? __('sales_chat_admin.states.closed') : ($statuses[$leadStatus] ?? $leadStatus) }}
                                        </span>
                                        @if ($leadRequeued && $leadStatus === \App\Models\Order::VIEWED)
                                            <small class="d-block text-info mt-25" data-chat-followup-context>{{ __('order_lead.processing_'.$lead->workflow_requeued_from) }}</small>
                                        @elseif ($leadStatus === 'new')
                                            <small class="d-block text-warning mt-25">
                                                {{ in_array($lead->workflow_requeued_from, ['noanswer', 'calllater'], true)
                                                    ? __('order_lead.'.($lead->workflow_requeued_from === 'noanswer' ? 'redial_noanswer' : 'redial_calllater'))
                                                    : __('sales_chat_admin.lead_waiting_for_call') }}
                                            </small>
                                        @elseif (in_array($leadStatus, ['noanswer', 'calllater'], true) && $lead->workflow_due_at)
                                            <small class="d-block text-muted mt-25">{{ __('order_lead.scheduled_for', ['time' => \Carbon\CarbonImmutable::parse($lead->workflow_due_at, config('app.timezone', 'Asia/Tbilisi'))->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) }}</small>
                                        @endif
                                        @if ($lead->workflow_operator_name)
                                            <small class="d-block text-muted mt-25">{{ $lead->workflow_operator_name }}</small>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a class="btn btn-sm btn-outline-info" href="{{ $leadUrl }}" title="{{ __('admin.open') }}">
                                            {!! $icon('eye', 'me-25') !!} {{ __('admin.open') }}
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($chatLeads->hasPages())
                    <div class="px-1 pt-1">{{ $chatLeads->links() }}</div>
                @endif
            </section>
        @endif

        <div class="table-responsive">
            <table class="table table-hover adm-table align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width:36px"></th>
                        <th class="text-nowrap" style="width:1%">{{ __('admin.order_number') }}</th>
                        <th class="text-nowrap" style="width:1%">{{ __('admin.customer') }}</th>
                        <th class="text-nowrap">{{ __('admin.payment_method') }}</th>
                        <th class="text-nowrap" style="width:1%">{{ __('admin.order_picked_up_by') }}</th>
                        <th class="text-end text-nowrap" style="width:1%">{{ __('admin.total') }}</th>
                        <th class="text-center text-nowrap" style="width:1%">{{ __('installment_bank.column') }}</th>
                        <th class="text-center text-nowrap" style="width:1%">{{ __('admin.payment') }}</th>
                        <th class="text-center text-nowrap" style="width:1%">{{ __('admin.status') }}</th>
                        <th class="text-end" style="width:1%">{{ __('admin.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        @php($isDeliveryHeld = isset($heldIds[$order->id]))
                        @php($isFollowup = \App\Services\OrderFollowup::isFollowup($order->status))
                        @php($queueStatus = $order->queueStatus())
                        @php($currentOpening = $order->status === \App\Models\Order::NEW ? $order->currentNewOpening : null)
                        @php($reminder = $order->status === \App\Models\Order::NEW ? $order->followupReminder : null)
                        <tr wire:key="o-{{ $order->id }}"
                            @class([
                                $isDeliveryHeld ? 'adm-row-held' : ($rowTint[$queueStatus] ?? ''),
                                'table-active' => in_array($order->id, $selected),
                            ])>
                            <td>
                                <input type="checkbox" class="form-check-input"
                                       value="{{ $order->id }}" wire:model.live="selected">
                            </td>

                            <td class="text-nowrap">
                                <a class="fw-bolder text-body" href="{{ route('admin.orders.show', $order) }}" wire:navigate>
                                    #{{ $order->number }}
                                </a>
                                @if ($reminder?->created_at)
                                    <small class="d-block text-body" data-order-requeued-at>{{ __('order_lead.requeued_at', ['time' => $reminder->created_at->copy()->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) }}</small>
                                    <small class="d-block text-muted">{{ __('order_lead.created_at', ['time' => $order->created_at->format('d.m.Y H:i')]) }}</small>
                                @else
                                    <small class="d-block text-muted">{{ $order->created_at->format('d.m.Y H:i') }}</small>
                                @endif
                            </td>

                            <td>
                                <span class="fw-bolder d-block">{{ $order->name }}</span>
                            </td>

                            <td class="text-nowrap">
                                <span class="adm-chip">
                                    {{ $methods->firstWhere('code', $order->payment)?->name ?: ($order->payment ?: '—') }}
                                </span>
                            </td>

                            <td class="text-nowrap">
                                @php($queuePickup = $order->status === \App\Models\Order::NEW ? $currentOpening : ($isFollowup ? $order->pickedUp : $order->queuePickup()))
                                @if ($queuePickup)
                                    <span class="d-block">{{ $queuePickup->user?->name ?? '—' }}</span>
                                    <small class="text-muted">{{ $queuePickup->created_at->format('d.m H:i') }}</small>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>

                            <td class="text-end fw-bolder text-nowrap">
                                {{ money($order->total) }}
                                @if (isset($approvalIds[$order->id]))
                                    <span class="badge rounded-pill badge-light-warning d-block mt-25">{{ __('admin.cash_approval_chip') }}</span>
                                @endif
                            </td>

                            <td class="text-center">
                                @if (isset($bankReplies[$order->id]))
                                    @include('livewire.admin.orders.partials.installment-bank-reply', ['reply' => $bankReplies[$order->id]])
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>

                            <td class="text-center">
                                @if ($order->is_paid)
                                    <span class="badge rounded-pill badge-light-success">{{ __('admin.paid') }}</span>
                                @else
                                    <span class="badge rounded-pill badge-light-danger">{{ __('admin.unpaid') }}</span>
                                @endif
                            </td>

                            <td class="text-center">
                                @if($isDeliveryHeld)
                                    <span class="badge rounded-pill adm-held-badge">{{ __('delivery.held') }}</span>
                                    <small class="text-muted d-block mt-50">{{ $statuses[$queueStatus] ?? $queueStatus }}</small>
                                @else
                                    @php($customTone = in_array($queueStatus, $customStatusTones, true))
                                    <span @class(['badge rounded-pill', 'adm-order-status-badge' => $customTone,
                                               'badge-light-'.($tone[$queueStatus] ?? 'secondary') => ! $customTone])
                                          data-order-status="{{ $queueStatus }}">
                                        {{ $statuses[$queueStatus] ?? $queueStatus }}
                                    </span>
                                @endif
                                @if ($isFollowup)
                                    @php($opening = $order->currentFollowupOpening)
                                    <small @class(['d-block mt-50', 'text-info' => $opening, 'text-muted' => ! $opening])>
                                        @if ($opening)
                                            {{ __('order_lead.followup_opened_by', ['operator' => $opening->user?->name ?? '—']) }}
                                            @if ($opening->created_at)
                                                <span class="text-nowrap">· {{ $opening->created_at->format('d.m H:i') }}</span>
                                            @endif
                                        @else
                                            {{ __('order_lead.followup_unopened') }}
                                        @endif
                                    </small>
                                @endif
                                @if ($reminder)
                                    <small @class(['d-block mt-50', 'text-info' => $currentOpening, 'text-warning' => !$currentOpening]) data-order-followup-context>
                                        {!! $icon('phone', 'me-25') !!}
                                        {{ __('order_lead.'.($currentOpening ? 'processing_' : 'redial_').($reminder->from === \App\Models\Order::NOANSWER ? 'noanswer' : 'calllater')) }}
                                    </small>
                                @elseif ($order->status === \App\Models\Order::CALLLATER && ! $order->is_paid)
                                    @php($deadline = $order->followupSchedule?->due_at)
                                    <small class="text-muted d-block mt-50">
                                        {{ $deadline ? __('order_lead.scheduled_for', ['time' => $deadline->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) : __('order_lead.callback_unscheduled') }}
                                    </small>
                                @endif
                            </td>

                            <td class="text-end text-nowrap">
                                <a class="btn btn-sm btn-icon btn-outline-secondary"
                                   href="{{ route('admin.orders.show', $order) }}"
                                   wire:navigate
                                   title="{{ __('admin.open') }}">
                                    {!! $icon('eye') !!}
                                </a>

                                @if (isset($awaiting[$order->id]))
                                    <button type="button" class="btn btn-sm btn-icon btn-outline-primary ms-25"
                                            wire:click="recheckPayment({{ $order->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="recheckPayment({{ $order->id }})"
                                            title="{{ __('admin.pay_ask_bank') }}">
                                        {!! $icon('refresh') !!}
                                    </button>
                                @endif

                                @if ($canDelete)
                                    <button type="button" class="btn btn-sm btn-icon btn-outline-danger ms-25"
                                            wire:click="deleteOrder({{ $order->id }})"
                                            wire:confirm="{{ __('admin.order_delete_confirm', ['number' => $order->number]) }}"
                                            title="{{ __('admin.order_delete') }}">
                                        {!! $icon('trash') !!}
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center text-muted py-4">
                                <span class="d-block mb-25">{!! $icon('cart') !!}</span>
                                {{ __('admin.nothing_here') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($orders->hasPages())
            <div class="card-body pt-1">{{ $orders->links() }}</div>
        @endif
    </x-admin.list-card>
</div>
