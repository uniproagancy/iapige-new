<div data-sms-marketing-consent style="grid-column:1 / -1;min-width:0;margin:8px 0 12px"
     @if($livewireConsent ?? true)
     x-data="{ clearAfterPhoneEdit(event) {
         if (!event.target.matches?.('input[type=tel]') || event.target.closest('form') !== this.$el.closest('form')) return;
         const checkbox = this.$el.querySelector('[data-sms-marketing-checkbox]');
         if (checkbox?.checked) {
             checkbox.checked = false;
             checkbox.dispatchEvent(new Event('change', { bubbles: true }));
         }
     } }"
     x-on:input.window="clearAfterPhoneEdit($event)" x-on:change.window="clearAfterPhoneEdit($event)"
     @endif>
    <label for="{{ $consentId }}" style="display:flex;align-items:flex-start;gap:8px;margin:0;font-size:12px;line-height:1.5;font-weight:400;cursor:pointer">
        <input id="{{ $consentId }}" type="checkbox" name="sms_marketing_consent" value="1"
               @if($livewireConsent ?? true) wire:model.live="smsMarketingConsent" @endif
               autocomplete="off" aria-describedby="{{ $consentId }}-help" data-sms-marketing-checkbox
               style="appearance:auto;flex:0 0 16px;width:16px;height:16px;min-height:16px;min-width:16px;margin:2px 0 0;padding:0;accent-color:#ff6b00;box-shadow:none">
        <span>{{ __('sms_marketing.opt_in') }}</span>
    </label>
    <small id="{{ $consentId }}-help" style="display:block;margin:4px 0 0 24px;font-size:12px;line-height:1.5;opacity:.85">{{ __('sms_marketing.withdrawal_info') }}</small>
    @if($livewireConsent ?? true)
        @error('smsMarketingConsent')<span class="ferror" role="alert">{{ $message }}</span>@enderror
    @endif
</div>
