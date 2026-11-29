<?php

namespace App\Modules\Communities\Rooms;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class RoomChanged implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    public function __construct(private int $room) {}

    public function broadcastOn(): array
    {
        return config('community_rooms.enabled') ? [new PrivateChannel('community.rooms.'.$this->room)] : [];
    }

    public function broadcastAs(): string
    {
        return 'room.changed';
    }

    public function broadcastQueue(): string
    {
        return 'community-rooms';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
