<?php

return [
    'rejection_cooldown_seconds' => max(0, (int) env('CONNECTION_REJECTION_COOLDOWN_SECONDS', 86400)),
    'cancellation_cooldown_seconds' => max(0, (int) env('CONNECTION_CANCELLATION_COOLDOWN_SECONDS', 900)),
];
