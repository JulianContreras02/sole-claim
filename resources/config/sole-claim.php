<?php

return [

    // Must be the connection your jobs write with; null uses the default one.
    'connection' => env('SOLE_CLAIM_CONNECTION'),

    // The prefix of that connection is added to it, as in the rest of Laravel.
    'table' => env('SOLE_CLAIM_TABLE', 'work_units'),

];
