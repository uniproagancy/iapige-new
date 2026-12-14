@php
    $icon = function (string $name, string $class = '') {
        $paths = [
            'back'   => '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
            'phone'  => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/>',
            'mail'   => '<path d="M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><polyline points="22,6 12,13 2,6"/>',
            'pin'    => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
            'money'  => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
            'clock'  => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
            'user'   => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
            'check'  => '<polyline points="20 6 9 17 4 12"/>',
            'box'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/>',
            'link'   => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'file'   => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
            'plus'   => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'minus'  => '<line x1="5" y1="12" x2="19" y2="12"/>',
            'trash'  => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/>',
            'sync'   => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
            'warn'   => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        ];

        return '<svg class="adm-ico '.$class.'" width="16" height="16" viewBox="0 0 24 24" fill="none"'
            .' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"'
            .' aria-hidden="true">'.($paths[$name] ?? '').'</svg>';
    };

    $tone = [
        'new' => 'primary', 'viewed' => 'warning',
        'completed' => 'success', 'cancelled' => 'secondary',
    ];
    $isPassiveAdmin = auth()->user()?->isAdmin() ?? false;
    $queueStatus = $order->queueStatus();
    $displayPickup = $order->status === \App\Models\Order::NEW ? $order->currentNewOpening : $queuePickup;
    $queueReturn = $order->status === \App\Models\Order::NEW ? $order->followupReminder : null;

    $cancellation = $order->status === \App\Models\Order::CANCELLED
        ? $events->where('type', 'status')->where('to', \App\Models\Order::CANCELLED)->sortByDesc('id')->first()
        : null;
    $cancellationReason = trim((string) $cancellation?->note);

    $initials = collect(preg_split('/\s+/', trim((string) $order->name)))
        ->filter()
        ->take(2)
        ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))
        ->implode('') ?: '?';

    $completingOrder = $delivery === 'courier' && $status === \App\Models\Order::COMPLETED
        && $order->status !== \App\Models\Order::COMPLETED && $this->editable();
@endphp

<div x-data="{
        enforceOutcome: @js(!$isPassiveAdmin),
        addressNavigationPending: false,
        addressNavigationBypass: false,
        outcomeNavigationBlocked: false,
        outcomePageUrl: '',
        outcomeHistoryKey: null,
        restoringOutcomePage: false,
        init() {
            this.outcomePageUrl = window.location.href;
            this.outcomeHistoryKey = window.navigation?.currentEntry?.key ?? null;
        },
        showOutcomeWarning() {
            this.outcomeNavigationBlocked = true;
            this.$nextTick(() => {
                this.$refs.outcomeSelect?.scrollIntoView({ block: 'center', behavior: 'smooth' });
                this.$refs.outcomeSelect?.focus({ preventScroll: true });
            });
        },
        restoreOutcomePage(event) {
            if (window.location.href === this.outcomePageUrl) {
                if (this.restoringOutcomePage) {
                    event.stopImmediatePropagation();
                    this.restoringOutcomePage = false;
                }
                return;
            }
            if (!this.enforceOutcome || !$wire.mustRecordOutcome) return;

            // Stop Livewire's history listener before it swaps the order or its cached entry.
            event.stopImmediatePropagation();
            this.showOutcomeWarning();
            if (this.restoringOutcomePage) return;

            if (this.outcomeHistoryKey && window.navigation?.traverseTo) {
                this.restoringOutcomePage = true;
                const traversal = window.navigation.traverseTo(this.outcomeHistoryKey);
                traversal.committed.catch(() => {});
                traversal.finished.catch(() => {
                    this.restoringOutcomePage = false;
                    if (this.$el.isConnected && window.location.href !== this.outcomePageUrl) {
                        this.returnToOrderFromBack();
                    }
                });
            } else {
                this.returnToOrderFromBack();
            }
        },
        returnToOrderFromBack() {
            this.restoringOutcomePage = true;
            window.history.forward();
        },
        async leaveWithAddress(event) {
            if (this.enforceOutcome && $wire.mustRecordOutcome) {
                event.preventDefault();
                this.showOutcomeWarning();
                return;
            }
            if (this.addressNavigationBypass || $wire.delivery !== 'courier'
                || $wire.address === $wire.savedAddress) return;
            event.preventDefault();
            if (this.addressNavigationPending) return;
            this.addressNavigationPending = true;
            const destination = String(event.detail.url);
            const historyNavigation = event.detail.history;
            try {
                const saved = await $wire.saveAddress();
                if (saved !== true) return;
                this.addressNavigationBypass = true;
                if (historyNavigation) window.location.replace(destination);
                else Livewire.navigate(destination);
            } finally {
                this.addressNavigationPending = false;
                this.addressNavigationBypass = false;
            }
        }
    }"
    x-on:livewire:navigate.document="leaveWithAddress($event)"
    x-on:popstate.window.capture="restoreOutcomePage($event)"
    x-on:beforeunload.window="if ((enforceOutcome && $wire.mustRecordOutcome) || ($wire.delivery === 'courier' && $wire.address !== $wire.savedAddress)) { $event.preventDefault(); $event.returnValue = ''; }">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-1 mb-2">
        <div class="d-flex align-items-center gap-1">
            <a class="btn btn-sm btn-icon btn-outline-secondary"
               href="{{ route('admin.orders') }}" wire:navigate
               title="{{ __('admin.orders') }}">
                {!! $icon('back') !!}
            </a>

            <h4 class="mb-0">#{{ $order->number }}</h4>

            <span class="badge rounded-pill badge-light-{{ $tone[$queueStatus] ?? 'secondary' }}" data-order-queue-status="{{ $queueStatus }}">
                {{ $statuses[$queueStatus] ?? $queueStatus }}
            </span>
            @if ($displayPickup?->user)
                <small class="text-muted">{{ __('order_lead.opened') }} {{ $displayPickup->user->name }} · {{ $displayPickup->created_at->format('d.m H:i') }}</small>
            @endif
            {{-- a method that has since been removed still has orders behind it --}}
            @php($method = \App\Models\PaymentMethod::withTranslation()->where('code', $order->payment)->first())

            <span class="badge rounded-pill badge-light-primary">
                {{ $method?->name ?: ($order->payment ?: '—') }}
            </span>

            @if ($order->payment === 'cash')
                <span class="badge rounded-pill badge-light-{{ $fulfillment?->hasCashReceipt() ? 'success' : 'warning' }}">{{ $fulfillment?->hasCashReceipt() ? __('delivery.cash_received') : __('delivery.cash_pending') }}</span>
            @else
                @if ($bankReply['summary'] ?? null)
                    @include('livewire.admin.orders.partials.installment-bank-reply', ['reply' => $bankReply])
                @endif
                <span class="badge rounded-pill badge-light-{{ $order->is_paid ? 'success' : 'danger' }}">
                    {{ __('admin.'.($order->is_paid ? 'paid' : 'unpaid')) }}
                </span>
            @endif

            @if (($responsibility['id'] ?? null) || $order->completedBy)
                <span class="badge rounded-pill badge-light-info">
                    {{ __('delivery.operator') }}: {{ $responsibility['name'] ?? $order->completedBy?->user?->name ?? __('delivery.unassigned') }}
                </span>
            @endif
        </div>

        <div class="d-flex align-items-center gap-1">
            <div class="d-flex flex-column align-items-end">
                <small class="{{ $queueReturn?->created_at ? 'text-body' : 'text-muted' }} d-flex align-items-center gap-25">
                    {!! $icon('clock') !!}
                    @if ($queueReturn?->created_at)
                        <span data-order-detail-requeued-at>{{ __('order_lead.requeued_at', ['time' => $queueReturn->created_at->copy()->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) }}</span>
                    @else
                        {{ $order->created_at->format('d.m.Y H:i') }}
                    @endif
                </small>
                @if ($queueReturn?->created_at)
                    <small class="text-muted">{{ __('order_lead.created_at', ['time' => $order->created_at->format('d.m.Y H:i')]) }}</small>
                @endif
            </div>

            @if (config('warranty.enabled') && auth()->user()?->isStaff())
                <a class="btn btn-sm btn-outline-primary" href="#order-warranty-panel">
                    {!! $icon('file') !!} საგარანტიო ტალონი
                </a>
            @endif

            @if ($fulfillment)
                <a class="btn btn-sm btn-outline-success" href="{{ route('admin.deliveries', ['q' => $order->number]) }}" wire:navigate>
                    {{ __('delivery.open_delivery') }}
                </a>
            @endif
            @if ($canSendToDelivery && (! $fulfillment || ($fulfillment->isHeld() && ! $fulfillment->isManuallySuspended())))
                <button type="button" class="btn btn-sm btn-outline-success" wire:click="sendToDelivery"
                        wire:confirm="{{ __('delivery.send_to_delivery_confirm') }}" wire:loading.attr="disabled">
                    {{ __($fulfillment ? 'delivery.activate_delivery' : 'delivery.send_to_delivery') }}
                </button>
            @endif

            <a class="btn btn-sm btn-outline-secondary"
               href="{{ route('admin.orders.invoice.preview', $order) }}" target="_blank" rel="noopener">
                {!! $icon('file', 'me-25') !!}{{ __('admin.invoice_open') }}
            </a>

            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.orders.invoice', $order) }}">
                {!! $icon('file', 'me-25') !!}{{ __('admin.invoice_download') }}
            </a>

            @if ($this->editable() && ! $completingOrder)
                <button type="button" class="btn btn-sm btn-primary"
                        wire:click="save" wire:loading.attr="disabled" wire:target="save">
                    {!! $icon('check', 'me-25') !!}{{ __('admin.order_save_changes') }}
                </button>
            @endif
        </div>
    </div>

    @if ($order->status === \App\Models\Order::CANCELLED)
        <section id="orderCancellationReason" data-order-cancellation-reason class="card border border-danger mb-2" aria-labelledby="orderCancellationReasonTitle">
            <div class="card-body">
                <h4 id="orderCancellationReasonTitle" class="card-title text-danger mb-1">{{ __('order_lead.cancel_reason_title') }}</h4>
                @if ($cancellationReason !== '')
                    <p class="mb-1 fw-semibold" style="white-space: pre-wrap; overflow-wrap: anywhere; font-size: 1.1rem">{{ $cancellationReason }}</p>
                @else
                    <p class="mb-1 text-warning">{{ __('order_lead.cancel_reason_missing') }}</p>
                @endif
                @if ($cancellation)
                    <div class="d-flex flex-wrap gap-1">
                        <span><strong>{{ __('order_lead.cancel_reason_author') }}:</strong> {{ $cancellation->user?->name ?: __('order_lead.cancel_author_unknown') }}</span>
                        @if ($cancellation->created_at)
                            <span><strong>{{ __('order_lead.cancel_reason_time') }}:</strong> {{ $cancellation->created_at->copy()->timezone('Asia/Tbilisi')->format('d.m.Y H:i') }}</span>
                        @endif
                    </div>
                @endif
            </div>
        </section>
    @endif

    @if (!$this->editable() || $order->status === \App\Models\Order::CANCELLED)
        <div class="alert alert-secondary">
            <div class="alert-body d-flex flex-wrap justify-content-between align-items-center gap-1">
                <span>{!! $icon('warn') !!}{{ __($this->editable() ? 'admin_order_edit.terminal_help' : ($order->status === \App\Models\Order::CANCELLED ? 'order_restore.help' : 'admin_order_edit.closed_help')) }}</span>
                @if (auth()->user()?->isStaff() && $order->status === \App\Models\Order::CANCELLED)
                    <button type="button" class="btn btn-success" wire:click="restoreOrder"
                            wire:loading.attr="disabled" wire:target="restoreOrder">
                        {!! $icon('sync', 'me-25') !!}{{ __('order_restore.button') }}
                    </button>
                @endif
            </div>
        </div>
    @elseif (!$this->financialDetailsEditable())
        <div class="alert alert-secondary"><div class="alert-body">{{ __('admin_order_edit.terminal_help') }}</div></div>
    @endif

    @if ($order->is_paid)
        <div class="alert alert-warning">
            <div class="alert-body d-flex align-items-start gap-50">
                {!! $icon('warn') !!}
                <span>{{ __('admin.order_paid_edit_warning', ['amount' => money($order->total)]) }}</span>
            </div>
        </div>
    @endif

    @if (config('warranty.enabled') && auth()->user()?->isStaff())
        <div id="order-warranty-panel">
            <livewire:admin.warranties.order-panel :order-id="$order->id" :key="'order-warranty-'.$order->id" />
        </div>
    @endif

    <div class="row">

        <div class="col-lg-8">
            {{-- the lines are the order and the form at once: what is read here
                 is what a correction changes, with no editor to open first --}}
            <x-admin.list-card :title="__('admin.items')" :count="collect($lines)->sum('qty')">
                <div class="card-body">
                    <label class="form-label" for="findProduct">{{ __('admin.order_find_product') }}</label>
                    <input type="search" id="findProduct" class="form-control"
                           wire:model.live.debounce.400ms="productSearch"
                           placeholder="{{ __('admin.order_find_product') }}" @disabled(! $this->financialDetailsEditable())>

                    @if ($found->isNotEmpty())
                        <div class="list-group mt-1">
                            @foreach ($found as $product)
                                <button type="button"
                                        class="list-group-item list-group-item-action d-flex justify-content-between align-items-center"
                                        wire:key="found-{{ $product->id }}"
                                        wire:click="add({{ $product->id }})" @disabled(! $this->financialDetailsEditable())>
                                    <span>
                                        <b>{{ trim(($product->brand?->name ?? '').' '.$product->name) }}</b>
                                        <small class="text-muted ms-50">#{{ $product->id }} · {{ $product->sku }}</small>
                                    </span>
                                    <span class="text-nowrap">
                                        {{ money($product->sellingPrice()) }}
                                        @if ($product->stock > 0)
                                            <span class="badge rounded-pill badge-light-success ms-50">{{ __('admin.order_in_stock', ['n' => $product->stock]) }}</span>
                                        @else
                                            <span class="badge rounded-pill badge-light-danger ms-50">{{ __('admin.order_no_stock') }}</span>
                                        @endif
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    @error('qty') <div class="text-danger mt-1">{{ $message }}</div> @enderror
                </div>

                <div class="table-responsive">
                    <table class="table mb-0 align-middle">
                        <thead>
                            <tr>
                                <th>{{ __('admin.name') }}</th>
                                <th class="text-end" style="width:130px">{{ __('admin.price') }}</th>
                                <th class="text-center" style="width:140px">{{ __('admin.qty') }}</th>
                                <th class="text-end" style="width:120px">{{ __('admin.total') }}</th>
                                <th style="width:50px"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($lines as $line)
                                @php($item = $order->items->firstWhere('product_id', $line['id']))
                                @php($photo = $item?->product?->images->first())
                                @php($slug = \App\Models\ProductTranslation::where([
                                        'product_id' => $line['id'],
                                        'locale' => 'ka',
                                    ])->first()?->slug)
                                <tr wire:key="line-{{ $line['id'] }}">
                                    <td>
                                        <div class="d-flex align-items-center gap-1">
                                            <span class="order-thumb flex-shrink-0">
                                                @if ($photo)
                                                    <img src="{{ $photo->url() }}" alt="{{ $line['name'] }}"
                                                         loading="lazy" width="48" height="48">
                                                @else
                                                    <span class="avatar avatar-md bg-light-secondary">
                                                        <span class="avatar-content">{!! $icon('box') !!}</span>
                                                    </span>
                                                @endif
                                            </span>

                                            <span>
                                                @if ($slug)
                                                    <a class="fw-bolder d-block text-body"
                                                       href="{{ route('product', $slug) }}" target="_blank" rel="noopener">
                                                        {{ $line['name'] }}
                                                    </a>
                                                @else
                                                    <span class="fw-bolder d-block">{{ $line['name'] }}</span>
                                                @endif

                                                <small class="text-muted">
                                                    {{ $line['sku'] }}
                                                    @if ($item?->is_preorder)
                                                        · <span class="text-info">{{ __('admin.preorder') }}</span>
                                                        @if ($item->release_date)
                                                            {{ $item->release_date->format('d.m.Y') }}
                                                        @endif
                                                    @endif
                                                </small>
                                            </span>
                                        </div>
                                    </td>

                                    <td class="text-end">
                                        {{ money($line['price']) }}

                                        @if ($line['agreed'] && (float) $line['today'] !== (float) $line['price'])
                                            <small class="d-block text-muted">
                                                {{ __('admin.order_price_today', ['amount' => money($line['today'])]) }}
                                            </small>
                                        @endif
                                    </td>

                                    <td class="text-center">
                                        <div class="btn-group btn-group-sm" role="group">
                                            <button type="button" class="btn btn-outline-secondary"
                                                    wire:click="decrement({{ $line['id'] }})" @disabled(! $this->financialDetailsEditable())>{!! $icon('minus') !!}</button>
                                            <span class="btn btn-outline-secondary disabled">{{ $line['qty'] }}</span>
                                            <button type="button" class="btn btn-outline-secondary"
                                                    wire:click="increment({{ $line['id'] }})" @disabled(! $this->financialDetailsEditable())>{!! $icon('plus') !!}</button>
                                        </div>
                                    </td>

                                    <td class="text-end fw-bolder">{{ money($line['sum']) }}</td>

                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-icon btn-outline-danger"
                                                wire:click="remove({{ $line['id'] }})" @disabled(! $this->financialDetailsEditable())>{!! $icon('trash') !!}</button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-3">{{ __('admin.order_needs_an_item') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="3" class="text-end text-muted">{{ __('checkout.subtotal') }}</td>
                                <td class="text-end">{{ money($subtotal) }}</td>
                                <td></td>
                            </tr>
                            @if ($order->discount)
                                <tr>
                                    <td colspan="3" class="text-end text-muted">{{ __('checkout.discount') }}</td>
                                    <td class="text-end text-success">−{{ money($order->discount) }}</td>
                                    <td></td>
                                </tr>
                            @endif
                            <tr>
                                <td colspan="3" class="text-end text-muted">
                                    {{ __('checkout.shipping') }}
                                    <button type="button" class="btn btn-sm btn-link p-0 ms-50"
                                            wire:click="recalculateShipping" @disabled(! $this->financialDetailsEditable())
                                            title="{{ __('admin.order_recalculate_shipping') }}">{!! $icon('sync') !!}</button>
                                </td>
                                <td class="text-end">{{ $shipping > 0 ? money($shipping) : __('checkout.free') }}</td>
                                <td></td>
                            </tr>
                            <tr>
                                <td colspan="3" class="text-end fw-bolder">{{ __('admin.total') }}</td>
                                <td class="text-end fw-bolder fs-5">{{ money($total) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </x-admin.list-card>

            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">{{ __('admin.history') }}</h4>
                </div>

                <div class="card-body">
                    @if ($events->isNotEmpty())
                        <ul class="timeline mb-2">
                            @foreach ($events as $event)
                                <li class="timeline-item" wire:key="e-{{ $event->id }}">
                                    <span class="timeline-point timeline-point-indicator
                                                 timeline-point-{{ $event->type === 'status' ? ($tone[$event->to] ?? 'primary') : 'secondary' }}"></span>

                                    <div class="timeline-event">
                                        <div class="d-flex justify-content-between flex-sm-row flex-column mb-sm-0 mb-1">
                                            <h6 class="mb-0">
                                                @if ($event->type === 'status')
                                                    {{ $statuses[$event->from] ?? $event->from }}
                                                    →
                                                    <b>{{ $statuses[$event->to] ?? $event->to }}</b>
                                                @else
                                                    {{ __('admin.comment') }}
                                                @endif
                                            </h6>

                                            <span class="timeline-event-time">{{ $event->created_at->format('d.m.Y H:i') }}</span>
                                        </div>

                                        @if ($event->note)
                                            <p class="mb-0">{{ $event->note }}</p>
                                        @endif

                                        @if ($event->user)
                                            <small class="text-muted d-flex align-items-center gap-25">
                                                {!! $icon('user') !!}{{ $event->user->name }}
                                            </small>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-muted">{{ __('admin.nothing_here') }}</p>
                    @endif

                    <div class="d-flex align-items-start gap-1">
                        <textarea class="form-control" rows="2" placeholder="{{ __('admin.add_note') }}"
                                  wire:model="note"></textarea>
                        <button type="button" class="btn btn-outline-primary text-nowrap" wire:click="addNote">
                            {{ __('admin.add') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">

            @if (auth()->user()?->isAdmin())
                <div class="card" id="order-responsible-operator">
                    <div class="card-header">
                        <h4 class="card-title mb-0">{{ __('admin_order_edit.operator') }}</h4>
                    </div>
                    <div class="card-body">
                        <label class="form-label" for="orderResponsibleOperator">{{ __('admin_order_edit.choose_operator') }}</label>
                        <select id="orderResponsibleOperator"
                                class="form-select @error('responsibleAgentId') is-invalid @enderror"
                                wire:model="responsibleAgentId" aria-describedby="orderResponsibleOperatorHelp">
                            <option value="">{{ __('admin_order_edit.choose_operator') }}</option>
                            @foreach ($responsibilityOperators as $operator)
                                <option value="{{ $operator->id }}">{{ $operator->name }}</option>
                            @endforeach
                        </select>
                        @error('responsibleAgentId') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        @error('responsibility') <div class="text-danger small mt-50" role="alert">{{ $message }}</div> @enderror
                        <small id="orderResponsibleOperatorHelp" class="d-block text-muted mt-50">{{ __('admin_order_edit.help') }}</small>
                        <button type="button" class="btn btn-outline-primary w-100 mt-1"
                                wire:click="saveResponsibleOperator" wire:loading.attr="disabled" wire:target="saveResponsibleOperator">
                            {{ __('admin_order_edit.save_operator') }}
                        </button>
                    </div>
                </div>
            @endif

            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">{{ __('admin.status') }}</h4>
                </div>

                <div class="card-body">
                    @if ($cash)
                        @if ($cash['needed'])
                            <div class="alert alert-warning p-1 mb-1">
                                {{ __('admin.cash_approval_needed', ['limit' => money($cash['limit'])]) }}
                                @can('owner')
                                    <button type="button" class="btn btn-warning btn-sm w-100 mt-50"
                                            wire:click="approveCash"
                                            wire:confirm="{{ __('admin.cash_approval_confirm', ['amount' => money($order->total)]) }}"
                                            wire:loading.attr="disabled" wire:target="approveCash">
                                        {{ __('admin.cash_approval_approve') }}
                                    </button>
                                @else
                                    <small class="d-block mt-25">{{ __('admin.cash_approval_wait') }}</small>
                                @endcan
                            </div>
                        @elseif ($cash['at'])
                            <div class="alert alert-success p-1 mb-1">
                                {{ __('admin.cash_approval_by', [
                                    'name' => $cash['by'] ?? '—',
                                    'at' => $cash['at']->format('d.m.Y H:i'),
                                    'amount' => money($cash['amount']),
                                ]) }}
                            </div>
                        @endif
                    @endif

                    <div id="order-outcome-warning" class="alert alert-warning p-1 mb-1"
                         role="alert" aria-live="assertive" x-show="enforceOutcome && outcomeNavigationBlocked && $wire.mustRecordOutcome" style="display:none">
                        {{ __('order_lead.record_status_to_leave') }}
                    </div>
                    <fieldset id="orderOutcome" x-ref="outcomeSelect" tabindex="-1"
                              class="mb-1" role="radiogroup" aria-labelledby="orderOutcomeLegend"
                              x-bind:aria-describedby="enforceOutcome && outcomeNavigationBlocked && $wire.mustRecordOutcome ? 'order-outcome-warning' : null"
                              aria-required="{{ $isPassiveAdmin ? 'false' : 'true' }}" @disabled($order->status === \App\Models\Order::CANCELLED)>
                        <legend id="orderOutcomeLegend" class="form-label float-none w-auto mb-50">
                            {{ __($isPassiveAdmin ? 'admin.status' : 'order_lead.record_outcome') }}
                        </legend>
                        <div class="row g-1">
                            @foreach ($outcomeStatuses as $value => $label)
                                <div class="col-12 col-sm-6 col-lg-12 col-xl-6" wire:key="order-outcome-{{ $value }}">
                                    <label for="orderOutcome-{{ $value }}"
                                           @class(['d-flex align-items-start gap-50 border rounded p-50 h-100',
                                               'border-primary bg-light-primary' => $status === $value])
                                           style="cursor:pointer">
                                        <input id="orderOutcome-{{ $value }}" type="radio" name="orderOutcome"
                                               class="form-check-input mt-25 flex-shrink-0" value="{{ $value }}"
                                               wire:model.live="status" @checked($status === $value) @required(!$isPassiveAdmin)>
                                        <span>{{ $label }}</span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                    @error('status') <div class="alert alert-danger p-1">{{ $message }}</div> @enderror
                    @if ($currentFollowupAt ?? null)
                        <small class="d-block text-muted mb-1">
                            {{ __('order_lead.callback_due', ['at' => $currentFollowupAt->copy()->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) }}
                        </small>
                    @elseif ($order->status === 'calllater')
                        <small class="d-block text-warning mb-1">{{ __('order_lead.callback_unscheduled') }}</small>
                    @endif
                    @if ($status === 'calllater')
                        <div class="row g-1">
                            <div class="col-12 col-sm-7 col-lg-12 col-xl-7">
                                <label class="form-label" for="orderFollowupDate">{{ __('order_lead.callback_date') }}</label>
                                <input id="orderFollowupDate" type="date"
                                       class="form-control @error('followupDate') is-invalid @enderror"
                                       wire:model="followupDate" required aria-required="true">
                                @error('followupDate') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-12 col-sm-5 col-lg-12 col-xl-5">
                                <label class="form-label" for="orderFollowupTime">{{ __('order_lead.callback_time') }}</label>
                                <input id="orderFollowupTime" type="text"
                                       class="form-control @error('followupTime') is-invalid @enderror"
                                       wire:model="followupTime" placeholder="{{ __('order_lead.callback_time_placeholder') }}"
                                       maxlength="5" autocomplete="off" spellcheck="false" required aria-required="true"
                                       aria-describedby="orderFollowupTimeHelp">
                                @error('followupTime') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                        </div>
                        <small id="orderFollowupTimeHelp" class="d-block text-muted mt-50">{{ __('order_lead.callback_time_format') }}</small>
                        @error('followupAt') <div class="text-danger small mt-50">{{ $message }}</div> @enderror
                        <small class="d-block text-muted mt-50 mb-1">{{ __('order_lead.reminder_calllater') }}</small>
                    @elseif ($status === 'noanswer')
                        <small class="d-block text-muted mb-1">{{ __('order_lead.reminder_noanswer') }}</small>
                    @endif
                    @if ($status === 'cancelled' && $order->status !== \App\Models\Order::CANCELLED)
                        <label class="form-label" for="orderCancelReason">{{ __('order_lead.cancel_reason_required') }}</label>
                        <textarea id="orderCancelReason" class="form-control mb-1 @error('note') is-invalid @enderror"
                                  rows="3" wire:model="note" maxlength="2000" required aria-required="true"></textarea>
                        @error('note') <div class="invalid-feedback d-block mb-1">{{ $message }}</div> @enderror
                    @endif
                    @error('paymentBank') <div class="alert alert-danger p-1">{{ $message }}</div> @enderror
                    @error('transferPayment') <div class="alert alert-danger p-1">{{ $message }}</div> @enderror
                    @error('cashApproval') <div class="alert alert-danger p-1">{{ $message }}</div> @enderror
                    @if ($completingOrder)
                        <div id="completionDelivery" class="border rounded p-1 mb-1">
                            <h5 class="mb-1">{{ __('admin.delivery') }}</h5>
                            <fieldset id="orderDeliveryRoute" class="mb-1" role="radiogroup" tabindex="-1"
                                      aria-labelledby="orderDeliveryRouteLegend" aria-required="true"
                                      @error('deliveryRoute') aria-invalid="true" aria-describedby="orderDeliveryRouteError" @enderror>
                                <legend id="orderDeliveryRouteLegend" class="form-label float-none w-auto mb-50">
                                    {{ __('order_delivery_route.label') }}
                                    <small class="text-danger ms-25">{{ __('order_delivery_route.required_label') }}</small>
                                </legend>
                                <div class="row g-1">
                                    @foreach (['courier', 'postal'] as $route)
                                        <div class="col-6" wire:key="order-delivery-route-{{ $route }}">
                                            <label for="orderDeliveryRoute-{{ $route }}"
                                                   @class(['d-flex align-items-start gap-50 border rounded p-50 h-100', 'border-primary bg-light-primary' => $deliveryRoute === $route])
                                                   style="cursor:pointer">
                                                <input id="orderDeliveryRoute-{{ $route }}" type="radio" name="orderDeliveryRoute"
                                                       class="form-check-input mt-25 flex-shrink-0" value="{{ $route }}"
                                                       wire:model="deliveryRoute" @checked($deliveryRoute === $route) required>
                                                <span>{{ __('order_delivery_route.'.$route) }}</span>
                                            </label>
                                        </div>
                                    @endforeach
                                </div>
                                @error('deliveryRoute') <div id="orderDeliveryRouteError" class="text-danger small mt-50" role="alert">{{ $message }}</div> @enderror
                            </fieldset>
                            <label class="form-label" for="completionAddress">{{ __('checkout.address') }}</label>
                            <input id="completionAddress" type="text"
                                   class="form-control @error('completionAddress') is-invalid @enderror"
                                   wire:model="completionAddress" maxlength="255">
                            @error('completionAddress') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <label class="form-label mt-1" for="completionShipping">{{ __('order_delivery_route.courier_fee') }}</label>
                            <input id="completionShipping" type="number" step="0.01" min="0"
                                   class="form-control @error('shippingOverride') is-invalid @enderror"
                                   wire:model="shippingOverride">
                            @error('shippingOverride') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <label class="form-label mt-1" for="completionComment">{{ __('checkout.comment') }}</label>
                            <textarea id="completionComment" rows="2" class="form-control @error('comment') is-invalid @enderror"
                                      wire:model="comment"></textarea>
                            @error('comment') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    @endif

                    <button type="button" class="btn btn-primary w-100"
                            wire:click="changeStatus" wire:loading.attr="disabled" wire:target="changeStatus,restoreOrder"
                            @disabled($status === '' || $order->status === \App\Models\Order::CANCELLED)>
                        {{ __('admin.save') }}
                    </button>
                    @if ($order->status === \App\Models\Order::CANCELLED)
                        <small class="d-block text-muted mt-50">{{ __('order_restore.restore_first') }}</small>
                    @endif

                    @unless ($order->is_paid)
                        @if ($transaction)
                            <button type="button" class="btn btn-primary w-100 mt-1"
                                    wire:click="askBank"
                                    wire:loading.attr="disabled" wire:target="askBank">
                                <span wire:loading.remove wire:target="askBank">
                                    {!! $icon('money', 'me-25') !!}{{ __('admin.pay_ask_bank') }}
                                </span>
                                <span wire:loading wire:target="askBank">{{ __('admin.pay_asking') }}</span>
                            </button>

                        @endif

                        @if($order->payment !== 'cash')
                        <button type="button" class="btn btn-outline-success w-100 mt-1"
                                wire:click="markPaid"
                                wire:confirm="{{ __('admin.mark_paid_confirm') }}">
                            {!! $icon('money', 'me-25') !!}{{ __('admin.mark_paid') }}
                        </button>
                        @else
                            <small class="d-block text-muted mt-1">{{ __('delivery.cash_operator_help') }}</small>
                        @endif
                    @endunless
                </div>
            </div>

            <div @class(['card', 'border-primary' => $payLink])>
                <div class="card-header">
                    <h4 class="card-title mb-0 d-flex align-items-center gap-50">
                        @if ($payLink) {!! $icon('link') !!} @endif
                        {{ $payLink ? __('admin.pay_online') : __('admin.payment') }}
                    </h4>
                </div>

                <div class="card-body">
                    <label class="form-label" for="orderPayment">{{ __('admin.payment') }}</label>
                    <select id="orderPayment" class="form-select @error('payment') is-invalid @enderror"
                            wire:model.live="payment" @disabled(! $this->paymentEditable())>
                        @foreach ($methods as $method)
                            <option value="{{ $method->code }}" @disabled(! ($fits[$method->code] ?? true))>
                                {{ $method->name }}
                                @unless ($fits[$method->code] ?? true) — {{ __('admin.order_method_unavailable') }} @endunless
                            </option>
                        @endforeach
                    </select>
                    @error('payment') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    @if($payment === 'transfer')
                        <fieldset class="border-0 p-0 m-0" @disabled(! $this->paymentEditable() && ! ($order->payment === 'transfer' && ! $order->is_paid && $order->status !== \App\Models\Order::CANCELLED))>
                        <label class="form-label mt-1" for="orderPaymentBank">{{ __('delivery.payment_bank') }}</label>
                        @include('livewire.admin.orders.partials.payment-bank-select', [
                            'bankInputId' => 'orderPaymentBank',
                            'recordedPaymentBank' => $order->payment_bank,
                        ])
                        @error('paymentBank') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <small class="d-block text-muted mt-50">{{ __('delivery.transfer_bank_completion_help') }}</small>
                        </fieldset>
                    @endif

                    {{-- A payment already sitting at the bank holds the order: a
                         second one is never started while the first has not been
                         answered for, so the operator is told here rather than
                         finding out on the paying page. --}}
                    @if ($locked)
                        <div class="alert alert-warning mt-1 mb-0">
                            <div class="alert-body small">
                                {{ __('admin.order_payment_locked', ['driver' => $locked->driver]) }}
                            </div>
                        </div>
                    @endif

                    @if ($payLink)
                        <hr class="my-1">

                        <p class="text-muted small">
                            {{ __('admin.pay_link_note') }}
                        </p>

                        <div class="input-group mb-1">
                            <input type="text" class="form-control" readonly
                                   value="{{ $payLink }}"
                                   onfocus="this.select()">
                            {{-- copying the link sends whatever fee is typed with it --}}
                            <button type="button" class="btn btn-outline-secondary"
                                    x-on:click="
                                        $wire.carryShipping();
                                        const field = $el.previousElementSibling;
                                        field.select();
                                        field.setSelectionRange(0, 99999);
                                        if (navigator.clipboard) {
                                            navigator.clipboard.writeText(field.value);
                                        } else {
                                            document.execCommand('copy');
                                        }
                                        $el.textContent = @js(__('admin.copied'));
                                    ">
                                {{ __('admin.copy') }}
                            </button>
                        </div>

                        <button type="button" class="btn btn-outline-primary w-100 mb-1"
                                wire:click="sendPayLink" wire:loading.attr="disabled"
                                wire:confirm="{{ __('admin.pay_link_sms_confirm', ['phone' => $order->phone]) }}">
                            {!! $icon('phone', 'me-25') !!}{{ __('admin.pay_link_sms') }}
                        </button>

                        {{-- Credo lets an application lapse within minutes; this lets go
                             of the old one so the same link opens a new one --}}
                        <button type="button" class="btn btn-outline-warning w-100 mb-1"
                                wire:click="renewPayLink" wire:loading.attr="disabled" wire:target="renewPayLink"
                                wire:confirm="{{ __('admin.pay_link_renew_confirm') }}">
                            {!! $icon('sync', 'me-25') !!}{{ __('admin.pay_link_renew') }}
                        </button>

                        {{-- the tab is opened at once, while the click still counts as the
                             operator's, and pointed at the pay page once the fee is in --}}
                        <a class="btn btn-primary w-100" href="{{ $payLink }}" target="_blank" rel="noopener"
                           x-on:click.prevent="
                               const tab = window.open('', '_blank');
                               $wire.payHere().then(url => {
                                   if (! tab) { if (url) location.href = url; return; }
                                   if (url) { tab.opener = null; tab.location = url; } else { tab.close(); }
                               });
                           ">
                            {!! $icon('money', 'me-25') !!}{{ __('admin.pay_here') }}
                        </a>
                    @endif
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">{{ __('admin.customer') }}</h4>
                </div>

                <div class="card-body">
                    <div class="d-flex align-items-center gap-1 mb-1">
                        <div class="avatar avatar-md bg-light-primary">
                            <span class="avatar-content">{{ $initials }}</span>
                        </div>

                        <div>
                            @if ($order->user)
                                {{-- the customer's page is the owner's; an operator gets the name --}}
                                @can('owner')
                                    <a class="fw-bolder text-body d-block"
                                       href="{{ route('admin.users.show', $order->user) }}" wire:navigate>
                                        {{ $order->name }}
                                    </a>
                                @else
                                    <span class="fw-bolder d-block">{{ $order->name }}</span>
                                @endcan
                                <small class="text-muted">{{ __('admin.registered_customer') }}</small>
                            @else
                                <span class="fw-bolder d-block">{{ $order->name }}</span>
                                <small class="text-muted">{{ __('admin.guest_customer') }}</small>
                            @endif
                        </div>
                    </div>

                    <label class="form-label" for="orderName">{{ __('checkout.name') }}</label>
                    <input type="text" id="orderName" class="form-control @error('name') is-invalid @enderror"
                           wire:model="name" @disabled(! $this->editable())>
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror

                    <label class="form-label mt-1" for="orderPhone">{{ __('checkout.phone') }}</label>
                    {{-- the button dials what the order already holds, not what is
                         being typed into the field beside it --}}
                    <div class="input-group">
                        <input type="text" id="orderPhone" class="form-control @error('phone') is-invalid @enderror"
                               wire:model="phone" @disabled(! $this->editable())>
                        <a class="btn btn-outline-primary" href="{{ \App\Support\Phone::link($order->phone) }}"
                           title="{{ $order->phone }}">{!! $icon('phone') !!}</a>
                    </div>
                    @error('phone') <div class="text-danger small mt-25">{{ $message }}</div> @enderror

                    <label class="form-label mt-1" for="orderEmail">{{ __('checkout.email') }}</label>
                    <div class="input-group">
                        <input type="email" id="orderEmail" class="form-control @error('email') is-invalid @enderror"
                               wire:model="email" @disabled(! $this->editable())>
                        @if ($order->email)
                            <a class="btn btn-outline-secondary" href="mailto:{{ $order->email }}">{!! $icon('mail') !!}</a>
                        @endif
                    </div>
                    @error('email') <div class="text-danger small mt-25">{{ $message }}</div> @enderror
                </div>
            </div>

            @if (in_array($order->status, [\App\Models\Order::COMPLETED, \App\Models\Order::CANCELLED], true) || ! $this->editable())
                <div class="card">
                    <div class="card-header">
                        <h4 class="card-title mb-0">{{ __('admin.delivery') }}</h4>

                    </div>

                    <div class="card-body">
                        @if ($delivery === 'courier')
                            {{-- no city to pick: the address says where it goes --}}
                            <label class="form-label mt-1" for="orderAddress">{{ __('checkout.address') }}</label>
                            <input type="text" id="orderAddress" class="form-control @error('address') is-invalid @enderror"
                                   wire:model.live.blur="address" maxlength="255" @disabled(! $this->editable())>
                            @error('address') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <small class="text-muted mt-50" wire:loading.block wire:target="address,saveAddress">{{ __('order_address.saving') }}</small>
                            @if ($address !== '' && $address === $savedAddress && ! $errors->has('address'))
                                <small class="text-success mt-50" wire:loading.block.remove wire:target="address,saveAddress">{{ __('order_address.saved') }}</small>
                            @endif
                        @endif

                        <label class="form-label mt-1" for="orderShipping">{{ __('checkout.shipping') }}</label>
                        <input type="number" step="0.01" min="0" id="orderShipping"
                               class="form-control @error('shippingOverride') is-invalid @enderror"
                               placeholder="{{ __('admin.order_shipping_auto') }}"
                               wire:model.live.debounce.600ms="shippingOverride" @disabled(! $this->financialDetailsEditable())>
                        @error('shippingOverride') <div class="invalid-feedback">{{ $message }}</div> @enderror

                        <label class="form-label mt-1" for="orderComment">{{ __('checkout.comment') }}</label>
                        <textarea id="orderComment" rows="2" class="form-control" wire:model="comment" @disabled(! $this->editable())></textarea>
                    </div>
                </div>
            @endif


            @if ($this->editable() && ! $completingOrder)
                <div class="card">
                    <div class="card-body">
                        <button type="button" class="btn btn-primary w-100"
                                wire:click="save" wire:loading.attr="disabled" wire:target="save">
                            {!! $icon('check', 'me-25') !!}{{ __('admin.order_save_changes') }}
                        </button>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
