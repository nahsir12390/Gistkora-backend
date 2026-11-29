<?php

$accent = env('ADMIN_ACCENT_COLOR', '#36558f');

return [
    'accent' => is_string($accent) && preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? $accent : '#36558f',
];
