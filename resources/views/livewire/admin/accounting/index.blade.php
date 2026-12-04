<div class="accounting-board">
    <style>
        .accounting-board{--ac-border:#40485e;--ac-muted:#a6adc0;color:#d0d2d6}.accounting-board h3{color:#f0f2f8}.accounting-board .ac-top{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px}.accounting-board .ac-top p{margin:0;font-size:13px;color:var(--ac-muted);line-height:1.7}.accounting-board .ac-owner{padding:6px 10px;border:1px solid #ff790044;color:#ffb778;border-radius:8px;font-size:11px;white-space:nowrap;background:#ff790012}.accounting-board .ac-panel,.accounting-board .ac-card{background:#283046;border:1px solid var(--ac-border);border-radius:14px;margin-bottom:18px;overflow:hidden}.accounting-board .ac-filters{display:grid;grid-template-columns:minmax(150px,1fr) minmax(150px,1fr) auto;align-items:end;gap:14px;padding:18px}.accounting-board label{display:block;font-size:12px;color:var(--ac-muted);margin-bottom:7px}.accounting-board .form-control{min-height:42px}.accounting-board .ac-actions{display:flex;gap:8px;flex-wrap:wrap}.accounting-board .ac-primary{background:#ff7900;color:#fff;border-color:#ff7900}.accounting-board .ac-primary:hover{background:#ec7000;color:#fff}.accounting-board .ac-note{font-size:12px;line-height:1.7;color:var(--ac-muted);padding:0 18px 17px}.accounting-board .ac-period{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap}.accounting-board .ac-info{background:#ff79000d;border:1px solid #ff790044;border-radius:12px;padding:15px 18px;font-size:13px;line-height:1.8;margin-bottom:18px;color:#ebc39f}.accounting-board .ac-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:20px}.accounting-board .ac-stat{background:#283046;border:1px solid var(--ac-border);border-radius:14px;padding:18px}.accounting-board .ac-stat>span{display:block;font-size:12px;color:var(--ac-muted);margin-bottom:10px}.accounting-board .ac-stat strong{font-size:25px;color:#f0f2f8;font-weight:650;font-variant-numeric:tabular-nums}.accounting-board .ac-stat small{display:block;font-size:11px;color:var(--ac-muted);margin-top:8px}.accounting-board .ac-section{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;margin:24px 0 14px}.accounting-board .ac-section h3{font-size:18px;margin:0}.accounting-board .ac-muted{font-size:11px;color:var(--ac-muted);line-height:1.6}.accounting-board .ac-order-head{display:flex;justify-content:space-between;gap:14px;align-items:flex-start;flex-wrap:wrap;padding:16px 18px;border-bottom:1px solid #ffffff12}.accounting-board .ac-order-head a{color:#e8ecf5;font-weight:600;font-size:14px}.accounting-board .ac-order-head .ac-phone{color:#ffb778;font-size:12px;font-weight:400;margin-left:10px}.accounting-board .ac-order-meta{font-size:12px;color:var(--ac-muted);line-height:1.7;margin-top:5px}.accounting-board .ac-customer{color:#dfe4ef;font-size:13px;margin-top:7px}.accounting-board .ac-order-amount{text-align:right;font-size:12px;color:var(--ac-muted)}.accounting-board .ac-order-amount strong{display:block;font-size:21px;color:#f0f2f8;margin-bottom:5px}.accounting-board .ac-badge{display:inline-block;font-size:11px;padding:4px 8px;border-radius:6px;line-height:1.5;white-space:nowrap}.accounting-board .ac-badge-active{background:#ff9f4322;color:#ffbc7c}.accounting-board .ac-badge-delivered{background:#28c76f22;color:#6ee6a1}.accounting-board .ac-badge-held{background:#b369db26;color:#e1b4ff}.accounting-board .ac-badge-cancelled{background:#ea545522;color:#ff9293}.accounting-board table{width:100%;border-collapse:collapse;font-size:12px}.accounting-board th{background:#30394f;color:#b9c1d4;font-size:11px;font-weight:500;white-space:nowrap;padding:11px 16px}.accounting-board td{padding:13px 16px;vertical-align:middle;border-bottom:1px solid #ffffff0d}.accounting-board tbody tr:last-child td{border-bottom:0}.accounting-board .ac-product{min-width:220px;overflow-wrap:anywhere}.accounting-board .ac-product strong{display:block;font-size:13px;font-weight:500;color:#e3e8f3}.accounting-board .ac-product small{display:block;margin-top:4px}.accounting-board .ac-number{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.accounting-board .ac-empty{text-align:center;padding:38px 18px;color:var(--ac-muted);font-size:13px}.accounting-board .ac-pagination{margin:18px 0}.accounting-board .ac-pagination .pagination{margin-bottom:0}
        @media(max-width:1100px){.accounting-board .ac-filters{grid-template-columns:1fr 1fr}.accounting-board .ac-filters .ac-actions{grid-column:1/-1}}
        @media(max-width:575px){.accounting-board .ac-filters{padding:14px;gap:12px}.accounting-board .ac-actions .btn{flex:1}.accounting-board .ac-stats{grid-template-columns:1fr;gap:10px}.accounting-board .ac-stat{padding:14px}.accounting-board .ac-stat strong{font-size:22px}.accounting-board .ac-order-head{padding:14px}.accounting-board .ac-order-amount{width:100%;text-align:left;display:flex;gap:12px;align-items:center;justify-content:space-between}.accounting-board .ac-order-amount strong{margin:0;font-size:20px}.accounting-board .ac-order-head .ac-phone{display:block;margin:4px 0 0}.accounting-board th,.accounting-board td{padding:11px 12px}.accounting-board .ac-note{padding:0 14px 14px}}
        .accounting-board .ac-sections{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}
        .accounting-board .ac-bank-filters{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;padding:0 18px 18px}
        .accounting-board .ac-bank-table th,.accounting-board .ac-bank-table td{text-align:start}
        .accounting-board .ac-bank-table .ac-number{text-align:end}
        .accounting-board .ac-bank-table tbody tr:focus-within{background:#ffffff08}
        .accounting-board .ac-bank-order{color:#e8ecf5;font-weight:600;white-space:nowrap}
        .accounting-board .ac-bank-meta{display:block;margin-top:4px;color:var(--ac-muted);font-size:11px;line-height:1.5}
        .accounting-board .ac-bank-comment{display:block;max-width:28ch;margin-top:4px;overflow-wrap:anywhere;white-space:pre-line}
        .accounting-board .ac-bank-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
        .accounting-board .ac-bank-reject-form{display:grid;gap:8px;max-width:480px}
        .accounting-board .ac-bank-reject-form label{margin:0}
        .accounting-board .ac-badge-inactive{background:#8c97af22;color:#c0c8da}
        @media(max-width:900px){.accounting-board .ac-bank-filters{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:575px){.accounting-board .ac-bank-filters{grid-template-columns:1fr;gap:12px;padding:0 14px 14px}}
    </style>

    <div class="ac-top"><p>{{ $bankView ? __('bank_review.subtitle') : __('accounting.subtitle') }}</p><span class="ac-owner">{{ __('accounting.owner_only') }}</span></div>
    <nav class="ac-sections" aria-label="{{ __('bank_review.sections') }}">
        <button type="button" class="btn {{ $bankView ? 'btn-outline-secondary' : 'ac-primary' }}" wire:click="showSection('orders')" aria-pressed="{{ $bankView ? 'false' : 'true' }}">{{ __('accounting.title') }}</button>
        <button type="button" class="btn {{ $bankView ? 'ac-primary' : 'btn-outline-secondary' }}" wire:click="showSection('bank')" aria-pressed="{{ $bankView ? 'true' : 'false' }}">{{ __('bank_review.title') }}</button>
    </nav>
    <div class="ac-panel">
        <form wire:submit="applyFilters"><div class="ac-filters">
            <div><label for="accounting-from">{{ __('accounting.from') }}</label><input id="accounting-from" type="date" class="form-control" wire:model="from" required>@error('from')<small class="text-danger">{{ $message }}</small>@enderror</div>
            <div><label for="accounting-to">{{ __('accounting.to') }}</label><input id="accounting-to" type="date" class="form-control" wire:model="to" required>@error('to')<small class="text-danger">{{ $message }}</small>@enderror</div>
            <div class="ac-actions"><button type="submit" class="btn ac-primary" wire:loading.attr="disabled">{{ $bankView ? __('bank_review.apply') : __('accounting.apply') }}</button><button type="button" class="btn btn-outline-secondary" wire:click="today">{{ __('accounting.today') }}</button><button type="button" class="btn btn-outline-success" wire:click="download" wire:loading.attr="disabled" wire:target="download">{{ __('accounting.download') }}</button></div>
        </div></form>
        @if ($bankView)
            <div class="ac-bank-filters">
                <div>
                    <label for="accounting-bank-group">{{ __('bank_review.bank') }}</label>
                    <select class="form-control" id="accounting-bank-group" wire:model.live="bankGroup">
                        <option value="">{{ __('bank_review.all_banks') }}</option>
                        @foreach ($bankGroups as $code => $bankName)
                            <option value="{{ $code }}">{{ $bankName }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="accounting-payment-method">{{ __('bank_review.payment_method') }}</label>
                    <select class="form-control" id="accounting-payment-method" wire:model.live="paymentMethod">
                        <option value="">{{ __('bank_review.all_payment_methods') }}</option>
                        @foreach ($paymentMethods as $code => $name)
                            <option value="{{ $code }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="accounting-bank-status">{{ __('bank_review.status') }}</label>
                    <select class="form-control" id="accounting-bank-status" wire:model.live="bankStatus">
                        <option value="">{{ __('bank_review.all_statuses') }}</option>
                        @foreach ($bankStatuses as $status)
                            <option value="{{ $status }}">{{ __('bank_review.statuses.'.$status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="accounting-delivery-status">{{ __('bank_review.delivery_status') }}</label>
                    <select class="form-control" id="accounting-delivery-status" wire:model.live="deliveryStatus">
                        <option value="">{{ __('bank_review.all_delivery_statuses') }}</option>
                        @foreach ($deliveryStatuses as $status)
                            <option value="{{ $status }}">{{ __('bank_review.delivery_statuses.'.$status) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        @endif
        <div class="ac-note ac-period"><span>{{ __('accounting.period_note') }}</span><strong>{{ $appliedFrom }} — {{ $appliedTo }}</strong></div>
    </div>

    @if ($bankView)
        @if (session('bankReviewMessage'))
            <div class="alert alert-success" role="status">{{ session('bankReviewMessage') }}</div>
        @endif
        @error('bankAction')
            <div class="alert alert-danger" role="alert">{{ $message }}</div>
        @enderror
        <div class="ac-panel table-responsive">
            <table class="ac-bank-table" aria-label="{{ __('bank_review.title') }}">
                <thead>
                    <tr>
                        <th scope="col">{{ __('bank_review.order') }}</th>
                        <th scope="col">{{ __('bank_review.customer') }}</th>
                        <th scope="col">{{ __('bank_review.payment_method') }}</th>
                        <th scope="col" class="ac-number">{{ __('bank_review.amount') }}</th>
                        <th scope="col">{{ __('bank_review.delivery_status') }}</th>
                        <th scope="col">{{ __('bank_review.status') }}</th>
                        <th scope="col">{{ __('bank_review.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr wire:key="bank-payment-{{ $payment['delivery_id'] }}">
                            <td>
                                <a class="ac-bank-order" href="{{ route('admin.orders.show', $payment['order_id']) }}">{{ $payment['order_number'] }}</a>
                                <small class="ac-bank-meta">{{ $payment['date'] }}</small>
                            </td>
                            <td>
                                {{ $payment['customer_name'] }}
                                @if (filled($payment['operator_name']))
                                    <small class="ac-bank-meta">{{ __('bank_review.operator', ['name' => $payment['operator_name']]) }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $payment['payment_label'] ?: '—' }}
                                @if ($payment['bank'] !== null && ! str_contains($payment['payment_label'], $bankGroups[$payment['bank']]))
                                    <small class="ac-bank-meta">{{ $bankGroups[$payment['bank']] }}</small>
                                @endif
                            </td>
                            <td class="ac-number"><strong>{{ money($payment['amount_cents'] / 100, 2) }}</strong></td>
                            <td>
                                <span class="ac-badge ac-badge-{{ $payment['delivery_status'] === 'picked_up' ? 'active' : $payment['delivery_status'] }}">
                                    {{ __('bank_review.delivery_statuses.'.$payment['delivery_status']) }}
                                </span>
                            </td>
                            <td>
                                <span class="ac-badge ac-badge-{{ ['pending' => 'active', 'confirmed' => 'delivered', 'rejected' => 'cancelled', 'not_applicable' => 'inactive'][$payment['status']] }}">
                                    {{ __('bank_review.statuses.'.$payment['status']) }}
                                </span>
                                @if (filled($payment['comment']))
                                    <small class="ac-bank-meta ac-bank-comment">{{ $payment['comment'] }}</small>
                                @endif
                            </td>
                            <td>
                                <div class="ac-bank-actions">
                                    @if ($payment['can_approve'])
                                        <button type="button" class="btn btn-sm btn-outline-success" wire:click="approveBankPayment({{ $payment['delivery_id'] }})" wire:loading.attr="disabled" wire:target="approveBankPayment,rejectBankPayment">{{ __('bank_review.confirm') }}</button>
                                    @endif
                                    @if ($payment['can_reject'] && $rejectingDelivery !== $payment['delivery_id'])
                                        <button type="button" class="btn btn-sm btn-outline-danger" wire:click="beginBankRejection({{ $payment['delivery_id'] }})" wire:loading.attr="disabled" wire:target="approveBankPayment,rejectBankPayment">{{ __('bank_review.reject') }}</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if ($rejectingDelivery === $payment['delivery_id'] && $payment['can_reject'])
                            <tr wire:key="bank-rejection-{{ $payment['delivery_id'] }}">
                                <td colspan="7">
                                    <form class="ac-bank-reject-form" wire:submit="rejectBankPayment">
                                        <label for="bank-rejection-reason">{{ __('bank_review.reason') }}</label>
                                        <textarea id="bank-rejection-reason" class="form-control" rows="2" required maxlength="2000" wire:model="rejectionReason"></textarea>
                                        @error('rejectionReason')
                                            <small class="text-danger" role="alert">{{ $message }}</small>
                                        @enderror
                                        <div class="ac-bank-actions">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" wire:loading.attr="disabled" wire:target="rejectBankPayment">{{ __('bank_review.save_rejection') }}</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="cancelBankRejection" wire:loading.attr="disabled" wire:target="rejectBankPayment">{{ __('bank_review.cancel') }}</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="7"><div class="ac-empty">{{ __('bank_review.empty') }}</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="ac-pagination">{{ $payments->links() }}</div>
    @else
    <div class="ac-info">{{ __('accounting.excel_manual_help') }}</div>
    <div class="ac-stats">
        <div class="ac-stat"><span>{{ __('accounting.orders') }}</span><strong>{{ $totals['orders'] }}</strong><small>{{ __('accounting.preview_note') }}</small></div>
        <div class="ac-stat"><span>{{ __('accounting.planned_revenue') }}</span><strong>{{ money($totals['planned_revenue_cents'] / 100, 2) }}</strong><small>{{ __('accounting.status_note') }}</small></div>
        <div class="ac-stat"><span>{{ __('accounting.realized_revenue') }}</span><strong>{{ money($totals['realized_revenue_cents'] / 100, 2) }}</strong><small>{{ __('accounting.delivered_count', ['count' => $totals['delivered_orders']]) }}</small></div>
    </div>
    <div class="ac-section"><h3>{{ __('accounting.preview') }}</h3><small class="ac-muted">{{ __('accounting.export_all') }}</small></div>
    @forelse($orders as $order)
        <section class="ac-card" wire:key="accounting-order-{{ $order['delivery_id'] }}">
            <div class="ac-order-head"><div><a href="{{ route('admin.orders.show', $order['order_id']) }}">{{ $order['order_number'] }}</a><span class="ac-badge ac-badge-{{ $order['status'] }} ms-1">{{ __('accounting.status_'.$order['status']) }}</span><div class="ac-order-meta">{{ __('accounting.delivery_date') }}: {{ $order['delivery_date'] }}</div><div class="ac-customer">{{ $order['customer_name'] }} <a class="ac-phone" href="tel:{{ preg_replace('/[^+0-9]/', '', (string) $order['phone']) }}">{{ $order['phone'] }}</a></div></div><div class="ac-order-amount"><strong>{{ money($order['total_cents'] / 100, 2) }}</strong><span>{{ __('accounting.shipping') }}: {{ money($order['shipping_cents'] / 100, 2) }}</span></div></div>
            <div class="table-responsive"><table><thead><tr><th>{{ __('accounting.product') }}</th><th class="ac-number">{{ __('accounting.qty') }}</th><th class="ac-number">{{ __('accounting.sale_unit') }}</th><th class="ac-number">{{ __('accounting.sale_total') }}</th></tr></thead><tbody>
                @foreach($order['lines'] as $line)<tr wire:key="accounting-line-{{ $line['item_id'] }}"><td class="ac-product"><strong>{{ $line['name'] }}</strong><small class="ac-muted">{{ $line['supplier_name'] ?: __('accounting.supplier_missing') }} · {{ $line['sku'] }}</small></td><td class="ac-number">{{ $line['qty'] }}</td><td class="ac-number">{{ money($line['unit_sale_cents'] / 100, 2) }}</td><td class="ac-number"><strong>{{ money($line['sale_cents'] / 100, 2) }}</strong></td></tr>@endforeach
            </tbody></table></div>
        </section>
    @empty<div class="ac-panel ac-empty">{{ __('accounting.no_orders') }}</div>@endforelse
    <div class="ac-pagination">{{ $orders->links() }}</div>
    @endif
</div>
