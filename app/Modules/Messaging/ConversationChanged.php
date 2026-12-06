<?php

namespace App\Modules\Messaging;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ConversationChanged implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    /** @param list<int> $accounts */
    public function __construct(private array $accounts, public string $reason) {}

    public function broadcastOn(): array
    {
        return config('messaging.enabled')
            ? array_map(fn (int $account) => new PrivateChannel('messaging.users.'.$account), $this->accounts)
            : [];
    }

    public function broadcastAs(): string
    {
        return in_array($this->reason, ['notification_created', 'notification_read'], true) ? 'notifications.changed' : 'messaging.changed';
    }

    public function shouldBroadcastNow(): bool
    {
        return config('messaging.realtime');
    }

    public function broadcastQueue(): string
    {
        return 'private-messaging';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
