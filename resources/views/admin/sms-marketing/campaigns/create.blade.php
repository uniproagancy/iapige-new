@component('layouts.admin', ['title' => __('sms_campaigns.compose')])
    @include('admin.sms-marketing.campaigns._nav-offset')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
        <h4 class="mb-0">{{ __('sms_campaigns.compose') }}</h4>
        <div class="d-flex flex-wrap gap-50">
            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.sms-compose-tests') }}">{{ __('sms_campaigns.direct_test.title') }}</a>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.sms-consents') }}">{{ __('sms_campaigns.back_consents') }}</a>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.sms-campaigns') }}">{{ __('sms_campaigns.history') }}</a>
        </div>
    </div>
    <p class="text-muted">{{ __('sms_campaigns.audience_help') }}</p>
    <div class="alert alert-warning p-1">
        <span class="d-block mt-25">{{ __('sms_campaigns.cooldown', ['hours' => $cooldownHours]) }}</span>
        <span class="d-block mt-25">{{ __('sms_campaigns.segments') }}</span>
    </div>
    @if ($errors->any())
        <div class="alert alert-danger p-1" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <section class="card">
        <div class="card-body">
            <form method="GET" action="{{ route('admin.sms-campaigns.create') }}" data-campaign-filters>
                <fieldset>
                    <legend class="form-label float-none w-auto">{{ __('sms_campaigns.latest_status') }}</legend>
                    <div class="row g-50">
                        @foreach ($statuses as $value => $label)
                            <div class="col-12 col-sm-6 col-xl-4">
                                <label class="d-flex align-items-start gap-50 py-25" for="campaign-status-{{ $value }}">
                                    <input id="campaign-status-{{ $value }}" class="form-check-input mt-25" type="checkbox" name="statuses[]" value="{{ $value }}" @checked(in_array($value, $selectedStatuses, true))>
                                    <span>{{ $label }}</span>
                                </label>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
                <small class="text-muted d-block mt-50">{{ __('sms_campaigns.status_help') }}</small>
                <small class="text-muted d-block mt-25">{{ __('sms_campaigns.no_order_help') }}</small>
                <div class="row g-1 mt-25">
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="campaign-date-basis">{{ __('sms_campaigns.date_basis') }}</label>
                        <select id="campaign-date-basis" name="date_basis" class="form-select">
                            <option value="order" @selected($dateBasis === 'order')>{{ __('sms_campaigns.date_order') }}</option>
                            <option value="consent" @selected($dateBasis === 'consent')>{{ __('sms_campaigns.date_consent') }}</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4"><label class="form-label" for="campaign-from">{{ __('sms_campaigns.date_from') }}</label><input id="campaign-from" type="date" class="form-control" name="from" value="{{ $from }}"></div>
                    <div class="col-6 col-md-4"><label class="form-label" for="campaign-to">{{ __('sms_campaigns.date_to') }}</label><input id="campaign-to" type="date" class="form-control" name="to" value="{{ $to }}"></div>
                </div>
                <small class="text-muted d-block mt-50">{{ __('sms_campaigns.date_help') }}</small>
                <div class="d-flex flex-wrap gap-50 mt-1">
                    <button type="submit" class="btn btn-outline-primary">{{ __('sms_campaigns.apply_filters') }}</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.sms-campaigns.create') }}">{{ __('sms_campaigns.clear_filters') }}</a>
                </div>
            </form>
        </div>
    </section>

    @php($allSelected = filter_var(old('select_all', false), FILTER_VALIDATE_BOOLEAN))
    <form method="POST" action="{{ route('admin.sms-campaigns.preview') }}" data-campaign-compose data-filtered-eligible-count="{{ $filteredEligibleCount }}">
        @csrf
        @foreach ($selectedStatuses as $value)<input type="hidden" name="statuses[]" value="{{ $value }}">@endforeach
        <input type="hidden" name="date_basis" value="{{ $dateBasis }}"><input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
        <section class="card">
            <div class="card-header"><h5 class="card-title mb-0">{{ __('sms_campaigns.select_recipients') }}</h5></div>
            <div class="card-body py-1">
                <p class="text-muted mb-1">{{ __('sms_campaigns.selection_help') }}</p>
                <label class="d-flex align-items-start gap-50" for="campaign-select-all">
                    <input id="campaign-select-all" type="checkbox" class="form-check-input mt-25" name="select_all" value="1" data-campaign-select-all @checked($allSelected) @disabled($filteredEligibleCount === 0)>
                    <span class="fw-bolder">{{ __('sms_campaigns.select_all_filtered', ['count' => number_format($filteredEligibleCount)]) }}</span>
                </label>
                <small class="d-block text-muted mt-25">{{ __('sms_campaigns.select_all_help') }}</small>
                <p class="small mb-0 mt-50" aria-live="polite" data-campaign-selected-count>{{ __('sms_campaigns.selected_count', ['count' => 0]) }}</p>
                @if($personalizationUnavailableCount > 0)<small class="text-warning d-block mt-50" data-campaign-personalization-warning>{{ __('sms_campaigns.personalization_warning', ['count' => number_format($personalizationUnavailableCount)]) }}</small>@endif
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0" data-campaign-candidates>
                    <thead><tr><th style="width:40px"></th><th>{{ __('sms_campaigns.phone') }}</th><th>{{ __('sms_campaigns.order') }}</th><th>{{ __('sms_campaigns.status') }}</th><th>{{ __('sms_campaigns.interest') }}</th></tr></thead>
                    <tbody>
                        @forelse ($candidates as $candidate)
                            @php($consentId = (int) data_get($candidate, 'id', data_get($candidate, 'consent_id')))
                            @php($orderNumber = data_get($candidate, 'order_number'))
                            @php($orderStatus = data_get($candidate, 'order_status'))
                            @php($eligible = (bool) data_get($candidate, 'eligible', true))
                            @php($cooldownUntil = data_get($candidate, 'cooldown_until'))
                            <tr>
                                <td><input id="campaign-consent-{{ $consentId }}" type="checkbox" class="form-check-input" name="consent_ids[]" value="{{ $consentId }}" data-campaign-recipient data-campaign-eligible="{{ $eligible ? '1' : '0' }}" aria-label="{{ __('sms_campaigns.select_phone', ['phone' => data_get($candidate, 'phone')]) }}" @disabled(!$eligible || $allSelected) @checked(!$allSelected && $eligible && in_array((string) $consentId, array_map('strval', (array) old('consent_ids', [])), true))></td>
                                <td class="text-nowrap"><label for="campaign-consent-{{ $consentId }}" class="mb-0 fw-bolder">{{ data_get($candidate, 'phone') }}</label></td>
                                <td class="text-nowrap">
                                    @if ($orderNumber)
                                        @if(data_get($candidate, 'order_id'))<a href="{{ route('admin.orders.show', ['order' => data_get($candidate, 'order_id')]) }}" target="_blank" rel="noopener">#{{ $orderNumber }}</a>@else #{{ $orderNumber }} @endif
                                    @else — @endif
                                </td>
                                <td>{{ $statuses[$orderStatus] ?? $orderStatus ?? '—' }}
                                    @if(!$eligible)<small class="text-warning d-block" data-campaign-cooldown>{{ $cooldownUntil ? __('sms_campaigns.cooldown_until', ['time' => \Carbon\CarbonImmutable::parse($cooldownUntil, config('app.timezone', 'Asia/Tbilisi'))->timezone('Asia/Tbilisi')->format('d.m.Y H:i')]) : __('sms_campaigns.reasons.cooldown') }}</small>@endif
                                </td>
                                <td style="min-width:180px;overflow-wrap:anywhere">
                                    <span style="white-space:pre-line">{{ data_get($candidate, 'interest') ?: '—' }}</span>
                                    @if(data_get($candidate, 'personalization_ready'))
                                        <a class="small d-block mt-25" href="{{ data_get($candidate, 'product_link') }}" target="_blank" rel="noopener">{{ data_get($candidate, 'product_name') ?: __('sms_campaigns.product_link') }}</a>
                                    @else
                                        @php($productReason = data_get($candidate, 'personalization_reason'))
                                        <small class="text-warning d-block mt-25">{{ __('sms_campaigns.personalization_reasons.'.(in_array($productReason, ['no_product', 'ambiguous_product', 'product_unavailable'], true) ? $productReason : 'no_product')) }}</small>
                                    @endif
                                    @if(data_get($candidate, 'interest_link'))<a class="small d-block mt-25" href="{{ data_get($candidate, 'interest_link') }}" target="_blank" rel="noopener">{{ __('sms_campaigns.interest_link_kinds.'.(in_array(data_get($candidate, 'interest_link_kind'), ['product', 'category', 'home'], true) ? data_get($candidate, 'interest_link_kind') : 'home')) }}</a>@endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-2">{{ __('sms_campaigns.no_candidates') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($candidates->hasPages())<div class="card-body pb-0">{{ $candidates->links('pagination::bootstrap-5') }}</div>@endif
        </section>
        <section class="card">
            <div class="card-body">
                <label for="campaign-body" class="form-label">{{ __('sms_campaigns.body') }}</label>
                <textarea id="campaign-body" class="form-control @error('body') is-invalid @enderror" name="body" rows="5" maxlength="{{ $maxBodyLength }}" required aria-describedby="campaign-body-help">{{ old('body') }}</textarea>
                @error('body')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <button type="submit" form="campaign-direct-test-draft" formnovalidate class="btn btn-outline-primary mt-50" data-campaign-direct-test-open>{{ __('sms_campaigns.direct_test.open_without_recipients') }}</button>
                <small class="text-muted d-block mt-25">{{ __('sms_campaigns.direct_test.draft_help') }}</small>
                <div class="d-flex flex-wrap gap-50 mt-50">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-campaign-insert="{product_link}">{{ __('sms_campaigns.insert_product_link') }}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-campaign-insert="{product_name}">{{ __('sms_campaigns.insert_product_name') }}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-campaign-insert="{interest_link}">{{ __('sms_campaigns.insert_interest_link') }}</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-campaign-insert="{{ __('sms_campaigns.suggested_text') }}">{{ __('sms_campaigns.insert_suggestion') }}</button>
                </div>
                <small class="text-muted d-block mt-50">{{ __('sms_campaigns.personalization_help') }}</small>
                <small class="text-muted d-block mt-25">{{ __('sms_campaigns.interest_link_help') }}</small>
                <small class="text-warning d-block mt-25" role="status" data-campaign-template-feedback hidden></small>
                <small id="campaign-body-help" class="text-muted d-block mt-50">{{ __('sms_campaigns.body_help', ['count' => $maxBodyLength]) }}</small>
                <small class="text-muted d-block mt-25">{{ __('sms_campaigns.automatic_link_help') }}</small>
                <small class="text-muted d-block mt-25">{{ __('sms_campaigns.managed_footer') }}</small>
                <button type="submit" class="btn btn-primary mt-1" @disabled($filteredEligibleCount === 0)>{{ __('sms_campaigns.preview') }}</button>
            </div>
        </section>
    </form>
    <form id="campaign-direct-test-draft" method="POST" action="{{ route('admin.sms-compose-tests.draft') }}">
        @csrf
        <input type="hidden" name="body" value="">
    </form>
    @push('scripts')
        <script>
            (() => {
                const form = document.querySelector('[data-campaign-compose]');
                if (!form) return;
                const all = form.querySelector('[data-campaign-select-all]');
                const individuals = Array.from(form.querySelectorAll('[data-campaign-recipient]'));
                const selectedCount = form.querySelector('[data-campaign-selected-count]');
                const body = form.querySelector('[name=body]');
                const feedback = form.querySelector('[data-campaign-template-feedback]');
                const testDraft = document.getElementById('campaign-direct-test-draft');
                testDraft?.addEventListener('submit', () => { testDraft.elements.namedItem('body').value = body.value; });
                const sync = () => {
                    for (const checkbox of individuals) {
                        if (all.checked) checkbox.checked = false;
                        checkbox.disabled = all.checked || checkbox.dataset.campaignEligible !== '1';
                    }
                    const count = all.checked ? Number(form.dataset.filteredEligibleCount) : individuals.filter(checkbox => checkbox.checked && !checkbox.disabled).length;
                    selectedCount.textContent = @json(__('sms_campaigns.selected_count', ['count' => '__COUNT__'])).replace('__COUNT__', String(count));
                };
                all.addEventListener('change', sync);
                individuals.forEach(checkbox => checkbox.addEventListener('change', sync));
                form.querySelectorAll('[data-campaign-insert]').forEach(button => button.addEventListener('click', () => {
                    const token = button.dataset.campaignInsert;
                    const from = body.selectionStart ?? body.value.length;
                    const to = body.selectionEnd ?? from;
                    if (body.value.length - (to - from) + token.length > body.maxLength) {
                        feedback.hidden = false;
                        feedback.textContent = @json(__('sms_campaigns.body_limit', ['count' => '__COUNT__'])).replace('__COUNT__', String(body.maxLength));
                        return;
                    }
                    body.setRangeText(token, from, to, 'end');
                    feedback.hidden = true;
                    body.dispatchEvent(new Event('input', {bubbles: true}));
                    body.focus();
                }));
                sync();
            })();
        </script>
    @endpush
@endcomponent
