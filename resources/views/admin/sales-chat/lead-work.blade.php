@php
    $currentStatus = $leadWork['status'];
    $oldStatus = old('lead_status', '');
    $due = $leadWork['due_at']?->copy()->setTimezone('Asia/Tbilisi');
    $formatAt = static fn ($at) => $at?->copy()->setTimezone('Asia/Tbilisi')->format('d.m.Y H:i');
    $outcomeRequired = !auth()->user()?->isAdmin() && in_array($currentStatus, ['new', 'viewed'], true);
@endphp
<div class="border-top mt-1 pt-1" data-chat-lead-work>
    <div class="d-flex flex-wrap gap-50 align-items-center mb-50">
        <strong class="chat-heading">{{ __('chat_lead_work.workflow_title') }}</strong>
    </div>
    @if ($leadWork['opened_by'])
        <p class="chat-meta small mb-25">{{ __('order_lead.followup_opened_by', ['operator' => $leadWork['opened_by']->name]) }} · {{ $formatAt($leadWork['opened_at']) }}</p>
    @endif
    @if ($leadWork['updated_by'])
        <p class="chat-meta small mb-25">{{ __('chat_lead_work.last_status_by', ['name' => $leadWork['updated_by']->name]) }} · {{ $formatAt($leadWork['updated_at']) }}</p>
    @endif
    @if ($due)
        <p class="chat-meta small mb-50">{{ __('order_lead.callback_due', ['at' => $formatAt($due)]) }}</p>
    @endif
    @if (! in_array($currentStatus, ['closed', 'cancelled'], true))
        <form method="POST" action="{{ route('admin.sales-chat.lead-work', $selected) }}" data-lead-work-form
              data-result-required="{{ (int) $outcomeRequired }}" data-unsaved="{{ (int) ($oldStatus !== '') }}" class="mt-50">
            @csrf
            <input type="hidden" name="leads" value="{{ (int) $leadsOnly }}">
            <input type="hidden" name="filter" value="{{ $activeFilter }}">
            <input type="hidden" name="lead_version" value="{{ $leadWork['version'] }}">
            <label class="form-label" for="chat-lead-status">{{ __(auth()->user()?->isAdmin() ? 'admin.status' : 'order_lead.record_outcome') }}</label>
            <select class="form-select" id="chat-lead-status" name="lead_status" data-lead-status @required(!auth()->user()?->isAdmin())>
                <option value="" disabled @selected($oldStatus === '')>{{ __('chat_lead_work.choose_status') }}</option>
                @foreach (\App\Services\SalesChat\LeadWorkflow::OUTCOMES as $status)
                    <option value="{{ $status }}" @selected($oldStatus === $status)>{{ __('chat_lead_work.statuses.'.$status) }}</option>
                @endforeach
            </select>
            <div data-lead-time-fields class="row g-50 mt-50" @if ($oldStatus !== 'calllater') hidden @endif>
                <div class="col-6">
                    <label class="form-label" for="chat-lead-date">{{ __('order_lead.callback_date') }}</label>
                    <input class="form-control" type="date" id="chat-lead-date" name="lead_due_date" value="{{ old('lead_due_date', $due?->format('Y-m-d')) }}" data-lead-date @required($oldStatus === 'calllater') @disabled($oldStatus !== 'calllater')>
                </div>
                <div class="col-6">
                    <label class="form-label" for="chat-lead-time">{{ __('order_lead.callback_time') }} (24h)</label>
                    <input class="form-control" type="text" inputmode="numeric" id="chat-lead-time" name="lead_due_time" value="{{ old('lead_due_time', $due?->format('H:i')) }}" placeholder="15:30" pattern="(?:[01][0-9]|2[0-3]):?[0-5][0-9]" maxlength="5" data-lead-time @required($oldStatus === 'calllater') @disabled($oldStatus !== 'calllater')>
                    <small class="chat-meta">{{ __('chat_lead_work.time_help') }}</small>
                </div>
            </div>
            <p class="chat-meta small mt-50 mb-0" data-lead-noanswer @if ($oldStatus !== 'noanswer') hidden @endif>{{ __('order_lead.reminder_noanswer') }}</p>
            <label class="form-label mt-50" for="chat-lead-note">{{ __('chat_lead_work.note') }}</label>
            <textarea class="form-control" id="chat-lead-note" data-lead-note name="lead_note" rows="2" maxlength="2000" @required($oldStatus === 'cancelled')>{{ old('lead_note') }}</textarea>
            <small class="chat-meta" data-lead-cancel-note @if ($oldStatus !== 'cancelled') hidden @endif>{{ __('order_lead.cancel_reason_required') }}</small>
            <div class="d-flex gap-50 flex-wrap align-items-center mt-50">
                <button type="submit" class="btn btn-primary btn-sm">{{ __('chat_lead_work.save') }}</button>
                <a href="{{ route('admin.orders') }}" class="btn btn-outline-light btn-sm">{{ __('chat_lead_work.open_common_queue') }}</a>
                @if ($outcomeRequired)
                    <span class="badge chat-work--viewed">{{ __('order_lead.result_required') }}</span>
                @endif
            </div>
            <p class="chat-meta small mt-50 mb-0">{{ __('chat_lead_work.completion_hint') }}</p>
        </form>
    @endif
    @if ($leadWork['history']->isNotEmpty())
        <details class="small mt-1">
            <summary class="chat-heading">{{ __('chat_lead_work.history') }}</summary>
            @foreach ($leadWork['history']->take(12) as $event)
                <div class="border-top pt-50 mt-50">
                    <div>{{ $formatAt($event->created_at) }} · {{ $event->user?->name ?? __('chat_lead_work.system') }} · {{ __('chat_lead_work.events.'.$event->type) }}</div>
                    @if ($event->to)<div class="chat-meta">{{ __('chat_lead_work.statuses.'.$event->to) }}</div>@endif
                    @if ($event->note)<div class="text-break" style="white-space:pre-wrap">{{ $event->note }}</div>@endif
                </div>
            @endforeach
        </details>
    @endif
</div>
