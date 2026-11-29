<?php

return [
    'body_max' => max(1, min(8000, (int) env('FEED_POST_MAX_LENGTH', 2000))),
    'comment_max' => max(1, min(4000, (int) env('FEED_COMMENT_MAX_LENGTH', 1000))),
    'image_count' => max(1, min(8, (int) env('FEED_IMAGE_MAX_COUNT', 4))),
    'image_kib' => max(1, min(8192, (int) env('FEED_IMAGE_MAX_KIB', 2048))),
    'page_max' => max(1, min(100, (int) env('FEED_PAGE_MAX', 40))),
    'page_default' => max(1, min(100, (int) env('FEED_PAGE_DEFAULT', 20))),
];
