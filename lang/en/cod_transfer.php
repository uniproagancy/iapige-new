<?php

return [
    'button' => 'Bank transfer',
    'title' => 'Choose bank transfer',
    'bank' => 'Bank',
    'choose_bank' => 'Choose a bank',
    'verification_required' => 'An admin must check and confirm the bank transfer before handover.',
    'help' => 'This changes the payment method only. Payment and handover are confirmed separately.',
    'submit' => 'Switch to bank transfer',
    'pending_review' => 'Bank transfer selected. Wait for admin bank verification before handing over the order.',
    'banks' => [
        'bog' => 'Bank of Georgia',
        'tbc' => 'TBC Bank',
    ],
    'errors' => [
        'bank' => 'Choose Bank of Georgia or TBC Bank.',
        'review_unavailable' => 'Bank verification is currently unavailable. The payment method was not changed.',
        'prior_review' => 'Bank verification history already exists for this order. Ask an admin to resolve it before changing the payment method.',
        'already_paid' => 'Payment is already recorded for this order. Refresh the delivery.',
        'transfer_unavailable' => 'Bank transfer can only be selected for a picked-up cash order awaiting delivery with no money received.',
    ],
    'events' => [
        'changed' => 'Bank transfer to :bank selected instead of cash; order amount :amount. Bank verification is required.',
    ],
];
