<?php

return [
    'title' => 'Edit order',
    'operator' => 'Responsible operator',
    'choose_operator' => 'Choose an operator',
    'save_operator' => 'Save operator',
    'help' => 'This order and its commission will be credited to the selected operator.',
    'terminal_help' => 'Correcting these details does not change the delivery or payment status.',
    'closed_help' => 'Only an administrator can change this order’s details.',
    'saved' => 'Responsible operator saved.',
    'unavailable' => 'The responsible operator cannot be changed for this order.',
    'invalid_operator' => 'Choose a valid operator or administrator.',
    'changed' => 'The responsible operator changed in another window. Refresh the page.',
    'events' => [
        'responsible_changed' => 'Responsible operator changed: :from → :to.',
    ],
];
