@component('layouts.admin', ['title' => __('sms_marketing_admin.title')])
    @php($formatTime = static fn ($time) => $time?->timezone('Asia/Tbilisi')->format('d.m.Y H:i') ?? '—')
    <h4 class="mb-50">{{ __('sms_marketing_admin.title') }}</h4>
    <p class="text-muted mb-2">{{ __('sms_marketing_admin.subtitle') }}</p>
    @if(session('owner_renewal_saved'))<div class="alert alert-success p-1" role="status" data-owner-consent-renewed>{{ __('sms_marketing_admin.owner_renewal.success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger p-1" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if (auth()->user()?->isAdmin() && \Illuminate\Support\Facades\Route::has('admin.sms-campaigns.create'))
        <div class="d-flex flex-wrap gap-1 mb-2">
            <a class="btn btn-primary" href="{{ route('admin.sms-campaigns.create') }}">{{ __('sms_campaigns.compose') }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.sms-campaigns') }}">{{ __('sms_campaigns.history') }}</a>
        </div>
    @endif

    <div class="row g-1 mb-2" data-marketing-consent-counts>
        @foreach (['total', 'active', 'withdrawn'] as $countKey)
            <div class="col-12 col-sm-4">
                <div class="card mb-0"><div class="card-body p-1">
                    <span class="text-muted d-block">{{ __('sms_marketing_admin.counts.'.$countKey) }}</span>
                    <strong class="fs-3" data-consent-count="{{ $countKey }}">{{ $installed ? number_format($counts[$countKey]) : '—' }}</strong>
                </div></div>
            </div>
        @endforeach
    </div>

    <section class="card" aria-labelledby="sms-consent-list-title">
        <div class="card-header"><h5 class="card-title mb-0" id="sms-consent-list-title">{{ __('sms_marketing_admin.customers') }}</h5></div>
        <div class="card-body">
            <form method="GET" action="{{ route('admin.sms-consents') }}" class="row g-1 align-items-end">
                <div class="col-12 col-md-5">
                    <label class="form-label" for="sms-consent-phone">{{ __('sms_marketing_admin.phone') }}</label>
                    <input id="sms-consent-phone" class="form-control @error('phone') is-invalid @enderror" type="search" inputmode="tel" name="phone" value="{{ $phone }}" maxlength="32" autocomplete="off" placeholder="+995 5XX XX XX XX">
                    @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="sms-consent-status">{{ __('sms_marketing_admin.status') }}</label>
                    <select id="sms-consent-status" class="form-select" name="status">
                        @foreach (['all', 'active', 'withdrawn'] as $option)
                            <option value="{{ $option }}" @selected($status === $option)>{{ __('sms_marketing_admin.'.$option) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-3 d-flex gap-50">
                    <button class="btn btn-primary" type="submit">{{ __('sms_marketing_admin.search') }}</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.sms-consents') }}">{{ __('sms_marketing_admin.reset') }}</a>
                </div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0" data-marketing-consent-list>
                <thead><tr>
                    <th>{{ __('sms_marketing_admin.phone') }}</th><th>{{ __('sms_marketing_admin.status') }}</th>
                    <th>{{ __('sms_marketing_admin.consented_at') }}</th><th>{{ __('sms_marketing_admin.withdrawn_at') }}</th>
                    <th>{{ __('sms_marketing_admin.source') }}</th><th>{{ __('sms_marketing_admin.version') }}</th>
                </tr></thead>
                <tbody>
                    @forelse ($consents ?? [] as $consent)
                        <tr>
                            <td class="text-nowrap fw-bolder">{{ $consent->phone }}</td>
                            <td><span class="badge rounded-pill badge-light-{{ $consent->is_subscribed ? 'success' : 'secondary' }}">{{ __('sms_marketing_admin.'.($consent->is_subscribed ? 'active' : 'withdrawn')) }}</span></td>
                            <td class="text-nowrap">{{ $formatTime($consent->consented_at) }}</td>
                            <td class="text-nowrap">{{ $formatTime($consent->withdrawn_at) }}</td>
                            <td>{{ $sources[$consent->source] ?? $consent->source }}</td>
                            <td><small>{{ $consent->text_version }}</small></td>
                        </tr>
                        @if(auth()->user()?->isAdmin() && ($ownerRenewalConsentId ?? null) !== null && (int) $consent->id === (int) $ownerRenewalConsentId && ! $consent->is_subscribed)
                            <tr data-owner-consent-renewal>
                                <td colspan="6">
                                    <form method="POST" action="{{ route('admin.sms-consents.owner-renewal', ['id' => $consent->id]) }}" class="border rounded p-1 my-50">
                                        @csrf
                                        <input type="hidden" name="revision" value="{{ $consent->revision }}">
                                        <h6 class="mb-50">{{ __('sms_marketing_admin.owner_renewal.title') }}</h6>
                                        <p class="text-muted small mb-50">{{ __('sms_marketing_admin.owner_renewal.help') }}</p>
                                        <label class="d-flex align-items-start gap-50" for="sms-owner-renewal-{{ $consent->id }}">
                                            <input id="sms-owner-renewal-{{ $consent->id }}" class="form-check-input mt-25" type="checkbox" name="confirm_own_consent" value="1" required>
                                            <span><span class="d-block mb-25">{{ __('sms_marketing_admin.owner_renewal.own_statement') }}</span>{{ __('sms_marketing.opt_in') }}</span>
                                        </label>
                                        <small class="text-muted d-block mt-50">{{ __('sms_marketing.withdrawal_info') }}</small>
                                        <button type="submit" class="btn btn-outline-primary mt-1">{{ __('sms_marketing_admin.owner_renewal.title') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-2">{{ __($installed ? 'sms_marketing_admin.empty' : 'sms_marketing_admin.unavailable') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($consents?->hasPages())<div class="card-body pb-0">{{ $consents->links('pagination::bootstrap-5') }}</div>@endif
    </section>

    <section class="card border-warning" aria-labelledby="sms-owner-tests-title" data-owner-sms-tests>
        <div class="card-header"><h5 class="card-title mb-0" id="sms-owner-tests-title">{{ __('sms_marketing_admin.owner_tests') }}</h5></div>
        <div class="card-body py-1"><p class="text-muted mb-0">{{ __('sms_marketing_admin.owner_tests_help') }}</p></div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr>
                    <th>{{ __('sms_marketing_admin.phone') }}</th><th>{{ __('sms_marketing_admin.test_consent') }}</th>
                    <th>{{ __('sms_marketing_admin.consented_at') }}</th><th>{{ __('sms_marketing_admin.withdrawn_at') }}</th>
                    <th>{{ __('sms_marketing_admin.version') }}</th><th>{{ __('sms_marketing_admin.test_send') }}</th>
                </tr></thead>
                <tbody>
                    @forelse ($ownerTests ?? [] as $test)
                        @php($send = $testSends->get($test->id))
                        @php($sendState = $send && in_array($send->state, ['reserved', 'accepted', 'rejected', 'unknown', 'suppressed'], true) ? $send->state : ($send ? 'unknown' : 'none'))
                        <tr>
                            <td class="text-nowrap">{{ $test->phone }}<small class="text-muted d-block">{{ $sources['owner_test'] }}</small></td>
                            <td><span class="badge rounded-pill badge-light-{{ $test->is_active ? 'warning' : 'secondary' }}">{{ __('sms_marketing_admin.'.($test->is_active ? 'active' : 'withdrawn')) }}</span></td>
                            <td class="text-nowrap">{{ $formatTime($test->consented_at) }}</td>
                            <td class="text-nowrap">{{ $formatTime($test->withdrawn_at) }}</td>
                            <td><small>{{ $test->text_version }}</small></td>
                            <td>{{ __('sms_marketing_admin.send_states.'.$sendState) }}
                                @if ($send)<small class="text-muted d-block text-nowrap">{{ $formatTime($send->finished_at ?? $send->reserved_at) }}</small>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-2">{{ __($ownerTests === null ? 'sms_marketing_admin.tests_unavailable' : 'sms_marketing_admin.tests_empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($testSends->isNotEmpty())<div class="card-body py-1"><small class="text-muted">{{ __('sms_marketing_admin.provider_note') }}</small></div>@endif
        @if ($ownerTests?->hasPages())<div class="card-body pb-0">{{ $ownerTests->links('pagination::bootstrap-5') }}</div>@endif
    </section>
    <p class="small text-muted">{{ __('sms_marketing_admin.timezone') }}</p>
@endcomponent
