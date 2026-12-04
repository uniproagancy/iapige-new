@php($summary = $reply['summary'] ?? null)
@if ($summary)
    @php($tone = match ($summary) {
        'processing' => 'warning',
        'issued' => 'success',
        'rejected' => 'danger',
        default => 'secondary',
    })
    <span class="badge rounded-pill badge-light-{{ $tone }} text-wrap" title="{{ __('installment_bank.column') }}">
        {{ __('installment_bank.summary.'.$summary) }}
    </span>
@else
    <span class="text-muted">—</span>
@endif
