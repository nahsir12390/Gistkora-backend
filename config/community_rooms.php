<?php

return [
    'enabled' => env('COMMUNITY_ROOMS_ENABLED', false) === true,
    'message_max' => max(1, min(4000, (int) env('COMMUNITY_ROOM_MESSAGE_MAX', 1000))),
];
