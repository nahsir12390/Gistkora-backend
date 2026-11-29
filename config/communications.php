<?php

return [
    'voice_enabled' => env('PRIVATE_VOICE_NOTES_ENABLED', false) === true,
    'notifications_enabled' => env('IN_APP_NOTIFICATIONS_ENABLED', false) === true,
    'push_enabled' => env('PUSH_NOTIFICATIONS_ENABLED', false) === true,
    'voice_max_kib' => max(1, min(10240, (int) env('VOICE_NOTE_MAX_KIB', 5120))),
    'voice_max_seconds' => max(1, min(300, (int) env('VOICE_NOTE_MAX_SECONDS', 120))),
    'ffmpeg' => env('FFMPEG_BINARY', 'ffmpeg'),
    'ffprobe' => env('FFPROBE_BINARY', 'ffprobe'),
    'firebase_project' => env('FIREBASE_PROJECT_ID'),
    'firebase_credentials' => env('FIREBASE_CREDENTIALS_PATH'),
];
