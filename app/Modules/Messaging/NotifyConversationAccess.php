<?php

namespace App\Modules\Messaging;

final class NotifyConversationAccess
{
    public function __construct(private ConversationAccess $access) {}

    public function changed(int $first, int $second): void
    {
        if (config('messaging.enabled') && $this->access->between($first, $second)->exists()) {
            event(new ConversationChanged([$first, $second], 'access_changed'));
        }
    }
}
