<?php

namespace App\Modules\Communities\Rooms;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Communities\ManageCommunity;
use App\Modules\Feed\FeedPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RoomMessages
{
    private const FIELDS = ['room_messages.id', 'room_messages.author_id', 'room_messages.body', 'room_messages.created_at'];

    public function __construct(
        private RoomAccess $access,
        private ManageCommunity $communities,
        private FeedPage $pager,
    ) {}

    public function history(int $viewer, int $community, int $room, int $size, ?string $cursor, ?int $after): array
    {
        $this->access->requireRoom($viewer, $community, $room);
        $query = $this->access->messages($viewer, $community, $room)->select(self::FIELDS);
        if ($after === null) {
            return $this->pager->read($query, 'room_messages.id', $viewer, 'room:'.$community.':'.$room, $size, $cursor);
        }

        $items = $query->where('room_messages.id', '>', $after)->orderBy('room_messages.id')->limit($size + 1)->get();
        $page = $items->take($size);

        return [
            'items' => $page,
            'next_after_id' => $page->last()?->id ?? $after,
            'has_more' => $items->count() > $size,
        ];
    }

    public function send(User $actor, int $community, int $room, string $clientId, string $body): array
    {
        return $this->communities->locked($actor, $community, function (object $locked) use ($actor, $community, $room, $clientId, $body): array {
            $this->access->requireRoom($actor->id, $community, $room);
            CommunityAccess::requireActivity($locked);
            $old = DB::table('room_messages')->where('room_id', $room)->where('author_id', $actor->id)
                ->where('client_message_id', $clientId)->first([...self::FIELDS, 'deleted_at']);
            if ($old) {
                if ($old->deleted_at !== null || $old->body !== $body) {
                    throw new ApiException(409, 'room_message_id_conflict', 'This message ID cannot be reused.');
                }
                unset($old->deleted_at);

                return [$old, 200];
            }
            $now = now();
            $id = DB::table('room_messages')->insertGetId([
                'room_id' => $room, 'author_id' => $actor->id, 'client_message_id' => $clientId, 'body' => $body,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $message = DB::table('room_messages')->where('id', $id)->first(self::FIELDS);
            event(new RoomChanged($room));

            return [$message, 201];
        });
    }

    public function delete(User $actor, int $community, int $room, int $message): void
    {
        $this->communities->locked($actor, $community, function () use ($actor, $community, $room, $message): void {
            $this->access->requireRoom($actor->id, $community, $room);
            $query = DB::table('room_messages')->where('room_id', $room)->where('id', $message)->where('author_id', $actor->id);
            abort_unless($query->exists(), 404);
            if ($query->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()])) {
                event(new RoomChanged($room));
            }
        });
    }

    public function report(User $actor, int $community, int $room, int $message, string $reason): void
    {
        $this->communities->locked($actor, $community, function () use ($actor, $community, $room, $message, $reason): void {
            $author = $this->access->messages($actor->id, $community, $room)->where('room_messages.id', $message)->value('room_messages.author_id');
            abort_if($author === null, 404);
            if ($author === $actor->id) {
                throw ValidationException::withMessages(['reason' => 'You cannot report your own message.']);
            }
            DB::table('room_message_reports')->upsert([[
                'message_id' => $message, 'reporter_id' => $actor->id, 'reason' => $reason,
                'created_at' => now(), 'updated_at' => now(),
            ]], ['message_id', 'reporter_id', 'reason'], ['reason']);
        });
    }
}
