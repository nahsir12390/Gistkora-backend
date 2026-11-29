<?php

return [
    'discovery_enabled' => env('DATING_DISCOVERY_ENABLED', false) === true,
    'matching_enabled' => env('DATING_MATCHING_ENABLED', false) === true,
    'pass_suppression_minutes' => max(1, min(525600, (int) env('DATING_PASS_SUPPRESSION_MINUTES', 10080))),
    'weights' => [
        'same_intention' => max(0, min(1000, (int) env('DATING_WEIGHT_SAME_INTENTION', 10))),
        'shared_interest' => max(0, min(1000, (int) env('DATING_WEIGHT_SHARED_INTEREST', 2))),
    ],
];
