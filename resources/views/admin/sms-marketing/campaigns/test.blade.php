@component('layouts.admin', ['title' => __('sms_campaigns.direct_test.title')])
    @include('admin.sms-marketing.campaigns._nav-offset')
    @php($formatTime = static fn ($time) => $time ? \Carbon\CarbonImmutable::parse($time)->timezone('Asia/Tbilisi')->format('d.m.Y H:i') : '—')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
        <h4 class="mb-0">{{ __('sms_campaigns.direct_test.title') }}</h4>
        <a class="btn btn-outline-secondary" href="{{ route('admin.sms-campaigns.create') }}">{{ __('sms_campaigns.direct_test.back_compose') }}</a>
    </div>
    <p class="text-muted">{{ __('sms_campaigns.direct_test.help') }}</p>
    @if($errors->any())<div class="alert alert-danger p-1" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('compose_test_state'))
        <div class="alert alert-info p-1" role="status" data-campaign-direct-test-result>{{ __('sms_campaigns.test_result') }}: {{ __('sms_campaigns.delivery_states.'.session('compose_test_state')) }} @if(session('compose_test_masked_phone')) · {{ session('compose_test_masked_phone') }} @endif</div>
    @endif
    <section class="card"><div class="card-body">
        <form method="POST" action="{{ route('admin.sms-compose-tests.send') }}" data-campaign-direct-test>
            @csrf
            <input type="hidden" name="request_token" value="{{ $requestToken }}">
            <label for="direct-test-body" class="form-label">{{ __('sms_campaigns.body') }}</label>
            <textarea id="direct-test-body" class="form-control @error('body') is-invalid @enderror" name="body" rows="5" maxlength="{{ $maxBodyLength }}" required aria-describedby="direct-test-body-help">{{ old('body', $draftBody ?? '') }}</textarea>
            @error('body')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="d-flex flex-wrap gap-50 mt-50">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-campaign-insert="{product_link}">{{ __('sms_campaigns.insert_product_link') }}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-campaign-insert="{product_name}">{{ __('sms_campaigns.insert_product_name') }}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-campaign-insert="{interest_link}">{{ __('sms_campaigns.insert_interest_link') }}</button>
                <button type="button" class="btn btn-sm btn-outline-primary" data-campaign-insert="{{ __('sms_campaigns.suggested_text') }}">{{ __('sms_campaigns.insert_suggestion') }}</button>
            </div>
            <small id="direct-test-body-help" class="text-muted d-block mt-50">{{ __('sms_campaigns.body_help', ['count' => $maxBodyLength]) }}</small>
            <small class="text-muted d-block mt-25">{{ __('sms_campaigns.direct_test.automatic_link_help') }}</small>
            <small class="text-warning d-block mt-25" role="status" data-campaign-template-feedback hidden></small>
            <div class="row g-1 mt-25">
                <div class="col-12 col-lg-7">
                    <label for="direct-test-product" class="form-label">{{ __('sms_campaigns.direct_test.product_url') }}</label>
                    <input id="direct-test-product" class="form-control @error('product_url') is-invalid @enderror" type="url" name="product_url" value="{{ old('product_url') }}" maxlength="2048" placeholder="https://iapi.ge/product/…" autocomplete="off">
                    @error('product_url')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <small class="text-muted d-block mt-25">{{ __('sms_campaigns.direct_test.product_help') }}</small>
                </div>
                <div class="col-12 col-lg-5">
                    <label for="direct-test-phone" class="form-label">{{ __('sms_campaigns.test_phone') }}</label>
                    <input id="direct-test-phone" class="form-control @error('test_phone') is-invalid @enderror" type="tel" name="test_phone" value="{{ old('test_phone') }}" maxlength="40" placeholder="5XX XX XX XX" autocomplete="off" required>
                    @error('test_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <p class="alert alert-light p-1 mt-1 mb-1">{{ __('sms_campaigns.direct_test.home_fallback') }} <a href="{{ rtrim(config('app.url'), '/') }}" target="_blank" rel="noopener">IAPI.GE</a></p>
            <label class="d-flex align-items-start gap-50" for="direct-test-attestation">
                <input id="direct-test-attestation" class="form-check-input mt-25" type="checkbox" name="test_attestation" value="1" required>
                <span>{{ __('sms_campaigns.test_attestation') }}</span>
            </label>
            @error('test_attestation')<small class="text-danger d-block">{{ $message }}</small>@enderror
            <small class="text-muted d-block mt-50">{{ __('sms_campaigns.direct_test.limit', ['count' => $testHourlyLimit]) }}</small>
            <small class="text-muted d-block mt-25">{{ __('sms_campaigns.segments') }}</small>
            <small class="text-muted d-block mt-25">{{ __('sms_campaigns.direct_test.footer_help') }}</small>
            <button type="submit" class="btn btn-primary mt-1" data-campaign-direct-test-send>{{ __('sms_campaigns.test_send') }}</button>
        </form>
    </div></section>
    <p class="small text-muted">{{ __('sms_campaigns.provider_note') }}</p>
    @if(count($testHistory) > 0)
        <section class="card" data-campaign-direct-test-history>
            <div class="card-header"><h5 class="card-title mb-0">{{ __('sms_campaigns.direct_test.history') }}</h5></div>
            <div class="table-responsive"><table class="table mb-0"><thead><tr><th>{{ __('sms_campaigns.test_phone') }}</th><th>{{ __('sms_campaigns.attempt_status') }}</th><th>{{ __('sms_campaigns.attempted_at') }}</th></tr></thead>
                <tbody>@foreach($testHistory as $test)<tr><td class="text-nowrap">{{ data_get($test, 'masked_phone') }}</td><td>{{ __('sms_campaigns.delivery_states.'.data_get($test, 'state')) }}</td><td class="text-nowrap">{{ $formatTime(data_get($test, 'provider_attempted_at') ?: data_get($test, 'created_at')) }}</td></tr>@endforeach</tbody>
            </table></div>
        </section>
    @endif
    @push('scripts')
        <script>
            (() => {
                const form = document.querySelector('[data-campaign-direct-test]');
                if (!form) return;
                const body = form.querySelector('[name=body]');
                const feedback = form.querySelector('[data-campaign-template-feedback]');
                form.querySelectorAll('[data-campaign-insert]').forEach(button => button.addEventListener('click', () => {
                    const text = button.dataset.campaignInsert;
                    const from = body.selectionStart ?? body.value.length;
                    const to = body.selectionEnd ?? from;
                    if (body.value.length - (to - from) + text.length > body.maxLength) {
                        feedback.hidden = false;
                        feedback.textContent = @json(__('sms_campaigns.body_limit', ['count' => '__COUNT__'])).replace('__COUNT__', String(body.maxLength));
                        return;
                    }
                    body.setRangeText(text, from, to, 'end');
                    feedback.hidden = true;
                    body.dispatchEvent(new Event('input', {bubbles: true}));
                    body.focus();
                }));
            })();
        </script>
    @endpush
@endcomponent
