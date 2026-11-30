<?php

return [
    'suspend' => 'Suspend',
    'resume' => 'Restore',
    'suspend_title' => 'Suspend this delivery',
    'resume_title' => 'Restore this delivery',
    'reason' => 'Reason for suspension',
    'reason_placeholder' => 'Why is this delivery temporarily on hold?',
    'suspended_at' => 'Suspended on',
    'card_help' => 'The courier sees this as on hold and cannot pick it up or deliver it. You can edit it, then restore it when ready, or cancel it if necessary.',
    'courier_card_help' => 'Delivery on hold. Do not pick up or deliver this order until it has been restored.',
    'suspend_help' => 'Temporarily suspend the delivery without cancelling the order or changing its payment. Enter the reason; it will be kept in history.',
    'resume_help' => 'Restore the delivery for the selected date. If the order still fails the normal readiness checks, it will remain on hold until an operator resolves them.',
    'current_date' => 'Previous delivery date',
    'resume_date' => 'Delivery date after restoration',
    'held_date_help' => 'Select All dates to find suspended deliveries from other dates.',
    'suspended_message' => 'Delivery suspended. The order is not cancelled.',
    'resumed_message' => 'Delivery restored.',
    'resumed_still_held' => 'Manual suspension removed. The order remains on hold until it passes the normal readiness checks.',
    'event_suspended' => 'Delivery manually suspended',
    'event_resumed' => 'Delivery suspension restored',
    'errors' => [
        'suspension_unavailable' => 'This delivery can no longer be suspended.',
        'suspension_not_active' => 'This delivery is no longer manually suspended and cannot be restored.',
        'resume_date_past' => 'Choose today or a later delivery day.',
    ],
];
