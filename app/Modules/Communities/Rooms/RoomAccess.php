<?php

namespace App\Modules\Communities\Rooms;

use App\Models\User;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class RoomAccess
{
    public function __construct(private CommunityAccess $communities) {}

    public function rooms(int $viewer): Builder
    {
        return DB::table('community_rooms')->where('community_rooms.status', 'active')
            ->whereExists($this->communities->visible($viewer, true)
                ->whereColumn('communities.id', 'community_rooms.community_id')->selectRaw('1'));
    }

    public function requireRoom(int $viewer, int $community, int $room): void
    {
        abort_unless($this->rooms($viewer)->where('id', $room)->where('community_id', $community)->exists(), 404);
    }

    public function messages(int $viewer, int $community, int $room): Builder
    {
        $query = DB::table('room_messages')->where('room_messages.room_id', $room)->whereNull('room_messages.deleted_at')
            ->join('users as message_author', 'message_author.id', '=', 'room_messages.author_id')
            ->whereExists($this->rooms($viewer)->where('community_id', $community)
                ->whereColumn('community_rooms.id', 'room_messages.room_id')->selectRaw('1'));

        return UserBlock::excludePeers(EligibilityPolicy::filterAdultAccounts($query, 'message_author'), $viewer, 'room_messages.author_id');
    }

    public function authorizeChannel(User $user, string $room): bool
    {
        return config('community_rooms.enabled')
            && preg_match('/\A[1-9][0-9]{0,17}\z/', $room) === 1
            && $user->canAccessAdultFeatures()
            && $this->rooms($user->id)->where('id', $room)->exists();
    }
}
