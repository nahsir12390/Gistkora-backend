<?php

namespace App\Modules\Messaging;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;

final readonly class ConversationTyping implements ShouldBroadcastNow, ShouldRescue
{
    public function __construct(private int $recipient, private int $conversation) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('messaging.users.'.$this->recipient);
    }

    public function broadcastAs(): string
    {
        return 'messaging.typing';
    }

    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->conversation];
    }
}
