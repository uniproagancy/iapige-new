@php
    $workRow = $lead && isset($workRows) ? $workRows->get($lead->id) : null;
    $selectedWork = !empty($leadWork) && ($leadWork['lead']->id ?? null) === $lead?->id ? $leadWork : null;
    $workStatus = $workRow?->workflow_status ?? ($selectedWork['status'] ?? null);
    $workRequeuedFrom = $workRow?->workflow_requeued_from ?? ($selectedWork['state']?->requeued_from ?? null);
    $workRequeued = $workStatus === 'new' && in_array($workRequeuedFrom, ['noanswer', 'calllater'], true);
    $hasWorkOutcome = $workStatus && !in_array($workStatus, ['new', 'viewed', 'closed'], true);
@endphp
@if ($lead?->order_id !== null)
    <span class="badge chat-badge--lead" data-chat-lead-marker>{{ __('sales_chat_admin.lead_order_created') }}</span>
@elseif ($workRequeued)
    <span class="badge chat-badge--lead" data-chat-lead-marker>{{ __('sales_chat_admin.lead_badge') }}</span>
    <span class="badge chat-badge--pending">{{ __('order_lead.redial_'.$workRequeuedFrom) }}</span>
@elseif ($hasWorkOutcome)
    <span class="badge chat-badge--lead" data-chat-lead-marker>{{ __('sales_chat_admin.lead_badge') }}</span>
    <span class="badge chat-work--{{ $workStatus }}">{{ __('chat_lead_work.statuses.'.$workStatus) }}</span>
@elseif ($lead?->status === \App\Models\CallbackRequest::NEW)
    <span class="badge chat-badge--pending" data-chat-lead-marker>{{ __('sales_chat_admin.lead_waiting_for_call') }}</span>
@elseif ($lead?->status === \App\Models\CallbackRequest::CALLED)
    <span class="badge chat-badge--lead" data-chat-lead-marker>{{ __('sales_chat_admin.states.called') }}</span>
@elseif ($lead?->status === \App\Models\CallbackRequest::CLOSED)
    <span class="badge chat-badge--operator" data-chat-lead-marker>{{ __('sales_chat_admin.states.closed') }}</span>
@else
    <span class="badge chat-badge--lead">{{ __('sales_chat_admin.lead_badge') }}</span>
@endif
@if (! $hasWorkOutcome && ! $workRequeued && $lead?->status === \App\Models\CallbackRequest::CALLED)
    <span class="chat-meta small align-self-center">
        @if ($lead->handler)
            {{ __('sales_chat_admin.lead_called_by', ['name' => $lead->handler->name]) }}
        @endif
        @if ($lead->handled_at)
            <time datetime="{{ $lead->handled_at->toIso8601String() }}">{{ $lead->handled_at->format('d.m H:i') }}</time>
        @endif
    </span>
@endif
