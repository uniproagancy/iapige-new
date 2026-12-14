@component('layouts.admin', ['title' => __('sms_campaigns.campaign', ['id' => $campaign->id])])
    @include('admin.sms-marketing.campaigns._nav-offset')
    @php($formatTime = static fn ($time) => $time ? \Carbon\CarbonImmutable::parse($time, config('app.timezone', 'Asia/Tbilisi'))->timezone('Asia/Tbilisi')->format('d.m.Y H:i') : '—')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
        <h4 class="mb-0">{{ __('sms_campaigns.campaign', ['id' => $campaign->id]) }}</h4>
        <div class="d-flex flex-wrap gap-50">
            <a class="btn btn-outline-secondary" href="{{ route('admin.sms-campaigns') }}">{{ __('sms_campaigns.history') }}</a>
            <a class="btn btn-outline-primary" href="{{ route('admin.sms-campaigns.create') }}">{{ __('sms_campaigns.new_draft') }}</a>
        </div>
    </div>
    @if($errors->any())<div class="alert alert-danger p-1" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <section class="card"><div class="card-body">
        <div class="d-flex flex-wrap gap-1 mb-1">
            <span class="badge badge-light-info">{{ __('sms_campaigns.states.'.$campaign->state) }}</span>
            <span>{{ __('sms_campaigns.recipients', ['count' => $counts['total']]) }}</span>
        </div>
        <dl class="row small mb-0">
            <dt class="col-sm-4">{{ __('sms_campaigns.created_at') }}</dt><dd class="col-sm-8">{{ $formatTime($campaign->created_at) }}</dd>
            @if(data_get($campaign->audience_filters, 'from') || data_get($campaign->audience_filters, 'to'))
                <dt class="col-sm-4">{{ __('sms_campaigns.date_basis') }}</dt><dd class="col-sm-8">{{ __('sms_campaigns.'.(data_get($campaign->audience_filters, 'date_basis', 'order') === 'consent' ? 'date_consent' : 'date_order')) }} · {{ data_get($campaign->audience_filters, 'from') ?: '—' }} — {{ data_get($campaign->audience_filters, 'to') ?: '—' }}</dd>
            @endif
            @if($campaign->state === 'preview')<dt class="col-sm-4">{{ __('sms_campaigns.expires_at') }}</dt><dd class="col-sm-8">{{ $formatTime($campaign->preview_expires_at) }}</dd>@endif
            @if($campaign->confirmed_at)<dt class="col-sm-4">{{ __('sms_campaigns.confirmed_at') }}</dt><dd class="col-sm-8">{{ $formatTime($campaign->confirmed_at) }}</dd>@endif
            @if($sendExpiresAt)<dt class="col-sm-4">{{ __('sms_campaigns.send_expires_at') }}</dt><dd class="col-sm-8">{{ $formatTime($sendExpiresAt) }}</dd>@endif
            @if($campaign->completed_at)<dt class="col-sm-4">{{ __('sms_campaigns.completed_at') }}</dt><dd class="col-sm-8">{{ $formatTime($campaign->completed_at) }}</dd>@endif
        </dl>
    </div></section>
    @if($canTest || $previewTests->isNotEmpty())
        <section class="card" data-campaign-test>
            <div class="card-body">
                <h5>{{ __('sms_campaigns.test_title') }}</h5>
                <p class="text-muted small">{{ __('sms_campaigns.test_help') }}</p>
                @if(session('preview_test_state'))<p class="alert alert-info p-1" role="status">{{ __('sms_campaigns.test_result') }}: {{ __('sms_campaigns.delivery_states.'.session('preview_test_state')) }}</p>@endif
                @if($canTest)
                    <form method="POST" action="{{ route('admin.sms-campaigns.test', $campaign) }}" data-campaign-test-form>
                        @csrf
                        <div class="row g-1">
                            <div class="col-12 col-md-5">
                                <label for="campaign-test-phone" class="form-label">{{ __('sms_campaigns.test_phone') }}</label>
                                <input id="campaign-test-phone" class="form-control @error('test_phone') is-invalid @enderror" type="tel" name="test_phone" value="{{ old('test_phone') }}" autocomplete="off" maxlength="40" placeholder="5XX XX XX XX" required>
                                @error('test_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-12 col-md-7">
                                <label for="campaign-test-sample" class="form-label">{{ __('sms_campaigns.test_sample') }}</label>
                                <select id="campaign-test-sample" class="form-select" name="sample_delivery_id">
                                    @foreach($deliveries as $sample)<option value="{{ data_get($sample, 'id') }}" @selected((string) old('sample_delivery_id') === (string) data_get($sample, 'id'))>#{{ data_get($sample, 'order_number') }} — {{ data_get($sample, 'interest') }}</option>@endforeach
                                </select>
                            </div>
                        </div>
                        <label for="campaign-test-attestation" class="d-flex align-items-start gap-50 mt-1">
                            <input id="campaign-test-attestation" class="form-check-input mt-25" type="checkbox" name="test_attestation" value="1" required>
                            <span>{{ __('sms_campaigns.test_attestation') }}</span>
                        </label>
                        @error('test_attestation')<small class="text-danger d-block">{{ $message }}</small>@enderror
                        <small class="text-muted d-block mt-50">{{ __('sms_campaigns.test_limit', ['count' => $testHourlyLimit]) }}</small>
                        <button type="submit" class="btn btn-outline-primary mt-1">{{ __('sms_campaigns.test_send') }}</button>
                    </form>
                @endif
                @if($previewTests->isNotEmpty())
                    <h6 class="mt-1">{{ __('sms_campaigns.test_history') }}</h6>
                    <ul class="list-unstyled small mb-0" data-campaign-test-history>
                        @foreach($previewTests as $test)<li class="py-25">{{ data_get($test, 'masked_phone') }} · {{ __('sms_campaigns.delivery_states.'.data_get($test, 'state')) }} · {{ $formatTime(data_get($test, 'provider_attempted_at') ?: data_get($test, 'finished_at')) }}</li>@endforeach
                    </ul>
                    <small class="text-muted d-block mt-50">{{ __('sms_campaigns.provider_note') }}</small>
                @endif
            </div>
        </section>
    @endif
    <section class="card"><div class="card-body">
        <h5>{{ __('sms_campaigns.offer_template') }}</h5>
        <div class="border rounded p-1" style="white-space:pre-wrap;overflow-wrap:anywhere" data-campaign-offer-template>{{ $campaign->body }}</div>
        <small class="text-muted d-block mt-50">{{ __('sms_campaigns.recipient_preview_help') }}</small>
        <small class="text-muted d-block mt-25">{{ __('sms_campaigns.automatic_link_help') }}</small>
        <small class="text-muted d-block mt-25">{{ __('sms_campaigns.managed_footer') }}</small>
    </div></section>
    <section class="card">
        <div class="card-header"><h5 class="card-title mb-0">{{ __('sms_campaigns.recipients', ['count' => $counts['total']]) }}</h5></div>
        <div class="table-responsive"><table class="table align-middle mb-0" data-campaign-preview-recipients>
            <thead><tr><th>{{ __('sms_campaigns.phone') }}</th><th>{{ __('sms_campaigns.order') }}</th><th>{{ __('sms_campaigns.status') }}</th><th>{{ __('sms_campaigns.interest') }}</th><th>{{ __('sms_campaigns.full_message') }}</th><th>{{ __('sms_campaigns.attempt_status') }}</th></tr></thead>
            <tbody>@foreach($deliveries as $delivery)
                @php($deliveryState = data_get($delivery, 'state'))
                @php($reason = data_get($delivery, 'reason_code'))
                @php($orderNumber = data_get($delivery, 'order_number'))
                @php($orderStatus = data_get($delivery, 'order_status'))
                <tr>
                    <td class="text-nowrap">{{ data_get($delivery, 'phone') }}</td>
                    <td class="text-nowrap">@if($orderNumber && data_get($delivery, 'order_id'))<a href="{{ route('admin.orders.show', ['order' => data_get($delivery, 'order_id')]) }}" target="_blank" rel="noopener">#{{ $orderNumber }}</a>@elseif($orderNumber) #{{ $orderNumber }} @else — @endif</td>
                    <td>{{ $statuses[$orderStatus] ?? $orderStatus ?? '—' }}</td>
                    <td style="min-width:160px;overflow-wrap:anywhere"><span style="white-space:pre-line">{{ data_get($delivery, 'interest') ?: '—' }}</span>
                        @if(str_contains($campaign->body, '{interest_link}') && data_get($delivery, 'personalization_context.interest_link'))<a class="small d-block mt-25" href="{{ data_get($delivery, 'personalization_context.interest_link') }}" target="_blank" rel="noopener">{{ __('sms_campaigns.interest_link_kinds.'.(in_array(data_get($delivery, 'personalization_context.interest_link_kind'), ['product', 'category', 'home'], true) ? data_get($delivery, 'personalization_context.interest_link_kind') : 'home')) }}</a>@endif
                    </td>
                    <td style="min-width:180px">
                        <details data-campaign-recipient-message>
                            <summary>{{ __('sms_campaigns.view_message') }}</summary>
                            <div class="border rounded p-50 mt-50" style="white-space:pre-wrap;overflow-wrap:anywhere" data-campaign-message-preview>{{ data_get($delivery, 'message_preview') }}</div>
                            <small class="text-muted d-block mt-25">{{ __('sms_campaigns.masked_link') }}</small>
                        </details>
                    </td>
                    <td>{{ __('sms_campaigns.delivery_states.'.$deliveryState) }}
                        @if($reason)<small class="text-muted d-block">{{ __('sms_campaigns.reasons.'.(in_array($reason, ['consent_changed', 'order_changed', 'interest_changed', 'product_changed', 'date_changed', 'cooldown', 'provider_unavailable', 'interrupted', 'expired'], true) ? $reason : 'other')) }}</small>@endif
                        @if(data_get($delivery, 'provider_attempted_at'))<small class="text-muted d-block">{{ $formatTime(data_get($delivery, 'provider_attempted_at')) }}</small>@endif
                    </td>
                </tr>
            @endforeach</tbody>
        </table></div>
    </section>
    <div class="d-flex flex-wrap gap-50 mb-1" data-campaign-results>
        @foreach(['accepted', 'rejected', 'unknown', 'skipped'] as $state)
            <span class="badge badge-light-{{ $state === 'accepted' ? 'info' : 'secondary' }}">{{ __('sms_campaigns.delivery_states.'.$state) }}: {{ $counts[$state] ?? 0 }}</span>
        @endforeach
    </div>
    <p class="text-muted small">{{ __('sms_campaigns.provider_note') }}</p>
    <section class="card" data-sms-campaign-actions data-process-url="{{ route('admin.sms-campaigns.process', $campaign) }}" data-process-delay-ms="{{ $processDelayMs }}">
        <div class="card-body">
            <div class="alert alert-warning p-1">
                <span class="d-block mt-25">{{ __('sms_campaigns.cooldown', ['hours' => $cooldownHours]) }}</span>
                <span class="d-block mt-25">{{ __('sms_campaigns.segments') }}</span>
                <span class="d-block mt-25">{{ __('sms_campaigns.send_window', ['minutes' => $sendWindowMinutes]) }}</span>
                <span class="d-block mt-25">{{ __('sms_campaigns.paced_delivery') }}</span>
            </div>
            @if($sendExpired)<p class="alert alert-warning p-1" data-campaign-send-expired>{{ __('sms_campaigns.send_expired') }}</p>@endif
            @if($canConfirm)
                <form method="POST" action="{{ route('admin.sms-campaigns.confirm', $campaign) }}" data-campaign-confirm>
                    @csrf
                    <input type="hidden" name="confirmation_token" value="{{ $confirmationToken }}">
                    <label class="d-flex align-items-start gap-50 mb-1" for="campaign-confirm-send">
                        <input id="campaign-confirm-send" type="checkbox" class="form-check-input mt-25" name="confirm_send" value="1" required>
                        <span>{{ __('sms_campaigns.confirm') }}</span>
                    </label>
                    <button class="btn btn-primary" type="submit" data-campaign-action>{{ __('sms_campaigns.send') }}</button>
                </form>
            @elseif($canProcess && $sendExpired)
                <button class="btn btn-outline-secondary" type="button" data-campaign-cleanup data-campaign-action>{{ __('sms_campaigns.close_remaining') }}</button>
                <small class="text-muted d-block mt-50">{{ __('sms_campaigns.cleanup_help') }}</small>
            @elseif($canProcess)
                <button class="btn btn-primary" type="button" data-campaign-resume data-campaign-action>{{ __('sms_campaigns.resume') }}</button>
            @endif
            <p class="text-muted small mt-1 mb-0">{{ __('sms_campaigns.send_checks') }}</p>
            <p class="small mt-1 mb-0" role="status" aria-live="polite" data-campaign-progress hidden></p>
            <a href="{{ route('admin.sms-campaigns.show', $campaign) }}" class="btn btn-sm btn-outline-secondary mt-1" data-campaign-refresh hidden>{{ __('sms_campaigns.refresh') }}</a>
        </div>
    </section>
    <p class="text-muted small">{{ __('sms_campaigns.timezone') }}</p>
    @push('scripts')
        <script>
            (() => {
                const actions = document.querySelector('[data-sms-campaign-actions]');
                if (!actions) return;
                const confirmation = actions.querySelector('[data-campaign-confirm]');
                const resume = actions.querySelector('[data-campaign-resume]');
                const cleanup = actions.querySelector('[data-campaign-cleanup]');
                const progress = actions.querySelector('[data-campaign-progress]');
                const refresh = actions.querySelector('[data-campaign-refresh]');
                const csrf = document.querySelector('meta[name=csrf-token]')?.content;
                const processDelay = Math.max(250, Number(actions.dataset.processDelayMs) || 250);
                let busy = false;
                let paused = false;
                const setBusy = value => {
                    busy = value;
                    actions.querySelectorAll('[data-campaign-action]').forEach(button => { button.disabled = value || paused; });
                };
                const post = async (url, form = null) => {
                    const response = await fetch(url, {method: 'POST', credentials: 'same-origin',
                        headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf}, body: form || new FormData()});
                    const result = await response.json();
                    if (!response.ok) {
                        const validation = response.status === 422 ? Object.values(result.errors || {}).flat()[0] : null;
                        throw new Error(validation || @json(__('sms_campaigns.paused')));
                    }
                    return result;
                };
                const run = async initial => {
                    let result = initial;
                    let previousRemaining = Number(result.remaining ?? result.counts?.queued);
                    let unknown = Number(result.counts?.unknown) || 0;
                    progress.hidden = false;
                    progress.textContent = @json(__('sms_campaigns.sending'));
                    if (result.sendExpired === true) throw new Error(@json(__('sms_campaigns.send_expired')));
                    while (result.canProcess === true) {
                        if (!Number.isSafeInteger(previousRemaining) || previousRemaining < 0) throw new Error(@json(__('sms_campaigns.paused')));
                        await new Promise(resolve => window.setTimeout(resolve, processDelay));
                        result = await post(actions.dataset.processUrl);
                        progress.textContent = @json(__('sms_campaigns.remaining', ['count' => '__COUNT__'])).replace('__COUNT__', String(result.remaining ?? ''));
                        const currentUnknown = Number(result.counts?.unknown) || 0;
                        if (currentUnknown > unknown || ['unknown', 'rejected', 'reserved'].includes(result.lastOutcome)) {
                            throw new Error(@json(__('sms_campaigns.paused')));
                        }
                        unknown = currentUnknown;
                        if (result.sendExpired === true) throw new Error(@json(__('sms_campaigns.send_expired')));
                        const remaining = Number(result.remaining);
                        if (result.canProcess === true && (!Number.isSafeInteger(remaining) || remaining < 0 || remaining >= previousRemaining)) {
                            throw new Error(@json(__('sms_campaigns.paused')));
                        }
                        previousRemaining = remaining;
                    }
                    progress.textContent = @json(__('sms_campaigns.refreshing'));
                    window.location.reload();
                };
                const attempt = async action => {
                    if (busy) return;
                    setBusy(true);
                    try { await action(); }
                    catch (error) {
                        paused = true;
                        progress.hidden = false;
                        progress.textContent = error instanceof Error ? error.message : @json(__('sms_campaigns.paused'));
                        refresh.hidden = false;
                    } finally { setBusy(false); }
                };
                confirmation?.addEventListener('submit', event => {
                    event.preventDefault();
                    if (!confirmation.reportValidity()) return;
                    void attempt(async () => {
                        const result = await post(confirmation.action, new FormData(confirmation));
                        confirmation.hidden = true;
                        await run(result);
                    });
                });
                resume?.addEventListener('click', () => { void attempt(() => run({canProcess: true, counts: @json($counts), remaining: @json($remaining)})); });
                cleanup?.addEventListener('click', () => {
                    void attempt(async () => {
                        await post(actions.dataset.processUrl);
                        progress.hidden = false;
                        progress.textContent = @json(__('sms_campaigns.refreshing'));
                        window.location.reload();
                    });
                });
            })();
        </script>
    @endpush
@endcomponent
