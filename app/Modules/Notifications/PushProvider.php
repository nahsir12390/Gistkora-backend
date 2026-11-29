<?php

namespace App\Modules\Notifications;

interface PushProvider
{
    public function send(#[\SensitiveParameter] string $token): PushResult;
}
