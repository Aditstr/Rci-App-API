<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Scenario definitions
|--------------------------------------------------------------------------
|
| Each worker maps to one real HTTP endpoint. The "order" flag only changes
| which worker is spawned first; both workers always run the same actions.
|
*/

return [
    'accept_race' => [
        'fixture' => 'queued',
        'workers' => [
            'a' => ['action' => 'accept', 'actor' => 'paralegal_a'],
            'b' => ['action' => 'accept', 'actor' => 'paralegal_b'],
        ],
    ],

    'release_vs_message' => [
        'fixture' => 'assigned',
        'workers' => [
            'a' => ['action' => 'release', 'actor' => 'paralegal_a'],
            'b' => ['action' => 'chat', 'actor' => 'client'],
        ],
    ],

    'cancel_vs_message' => [
        'fixture' => 'assigned',
        'workers' => [
            'a' => ['action' => 'cancel', 'actor' => 'client'],
            'b' => ['action' => 'chat', 'actor' => 'client'],
        ],
    ],

    'message_vs_complete' => [
        'fixture' => 'in_progress',
        'workers' => [
            'a' => ['action' => 'chat', 'actor' => 'client'],
            'b' => ['action' => 'complete', 'actor' => 'paralegal_a'],
        ],
    ],
];
