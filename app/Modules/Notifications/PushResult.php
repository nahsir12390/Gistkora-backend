<?php

namespace App\Modules\Notifications;

final readonly class PushResult
{
    public function __construct(public string $outcome, public int $retryAfter = 0) {}
}
