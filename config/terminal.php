<?php

// Requests per database second. Deployment values require a capacity review.
return [
    'source' => env('TERMINAL_UNPAIRED_SOURCE_RPS'),
    'profile' => env('TERMINAL_PROFILE_RPS'),
    'pairing' => env('TERMINAL_PAIRING_RPS'),
    'screen' => env('TERMINAL_SCREEN_RPS'),
    'unlock' => env('TERMINAL_UNLOCK_RPS'),
];
