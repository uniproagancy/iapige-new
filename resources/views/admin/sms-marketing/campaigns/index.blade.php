@component('layouts.admin', ['title' => __('sms_campaigns.history')])
    @include('admin.sms-marketing.campaigns._nav-offset')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
        <h4 class="mb-0">{{ __('sms_campaigns.history') }}</h4>
        <div class="d-flex flex-wrap gap-50">
            <a class="btn btn-primary" href="{{ route('admin.sms-campaigns.create') }}">{{ __('sms_campaigns.compose') }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.sms-consents') }}">{{ __('sms_campaigns.back_consents') }}</a>
        </div>
    </div>
    <p class="text-muted">{{ __('sms_campaigns.provider_note') }}</p>
    <div class="card"><div class="table-responsive">
        <table class="table align-middle mb-0" data-campaign-history>
            <thead><tr><th>#</th><th>{{ __('sms_campaigns.created_at') }}</th><th>{{ __('sms_campaigns.message') }}</th><th>{{ __('sms_campaigns.status') }}</th><th>{{ __('sms_campaigns.total') }}</th><th>{{ __('sms_campaigns.delivery_states.accepted') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($campaigns as $campaign)
                    <tr>
                        <td>{{ $campaign->id }}</td>
                        <td class="text-nowrap">{{ $campaign->created_at?->timezone('Asia/Tbilisi')->format('d.m.Y H:i') }}</td>
                        <td style="max-width:320px;overflow-wrap:anywhere">{{ \Illuminate\Support\Str::limit($campaign->body, 120) }}</td>
                        <td>{{ __('sms_campaigns.states.'.$campaign->state) }}</td>
                        <td>{{ $campaign->deliveries_count ?? '—' }}</td>
                        <td>{{ $campaign->accepted_count ?? '—' }}</td>
                        <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.sms-campaigns.show', $campaign) }}">{{ __('sms_campaigns.open') }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-muted text-center py-2">{{ __('sms_campaigns.empty_history') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>@if($campaigns->hasPages())<div class="card-body pb-0">{{ $campaigns->links('pagination::bootstrap-5') }}</div>@endif</div>
    <p class="text-muted small">{{ __('sms_campaigns.timezone') }}</p>
@endcomponent
