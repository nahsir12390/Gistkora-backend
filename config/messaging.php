<?php

return [
    'enabled' => env('PRIVATE_MESSAGING_ENABLED', false) === true,
    'realtime' => env('PRIVATE_MESSAGING_REALTIME_ENABLED', false) === true,
    'text_max' => max(1, min(8000, (int) env('PRIVATE_MESSAGE_TEXT_MAX', 2000))),
];
