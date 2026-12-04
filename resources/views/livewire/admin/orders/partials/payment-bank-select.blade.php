@php
    $transferBanks = \Illuminate\Support\Arr::only(\App\Services\Accounting\BankPaymentReview::groups(), ['bog', 'tbc', 'credo']);
    $recordedPaymentBank = $recordedPaymentBank ?? '';
@endphp

<select id="{{ $bankInputId }}" class="form-select @error('paymentBank') is-invalid @enderror" wire:model="paymentBank">
    <option value="">{{ __('delivery.payment_bank_missing') }}</option>
    @foreach ($transferBanks as $transferBank)
        <option value="{{ $transferBank }}">{{ $transferBank }}</option>
    @endforeach
    @if ($recordedPaymentBank !== '' && !in_array($recordedPaymentBank, $transferBanks, true))
        <option value="{{ $recordedPaymentBank }}">{{ $recordedPaymentBank }}</option>
    @endif
</select>
