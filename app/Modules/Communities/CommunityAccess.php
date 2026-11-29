<?php

namespace App\Modules\Communities;

use App\Http\Responses\ApiException;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CommunityAccess
{
    public static function requireActivity(object $community): void
    {
        if ($community->activity_restricted) {
            throw new ApiException(403, 'community_activity_restricted', 'Community activity is temporarily restricted.');
        }
    }

    public function available(int $viewer): Builder
    {
        $query = DB::table('communities')->join('users as community_owner', 'community_owner.id', '=', 'communities.owner_id')
            ->where('communities.status', 'active');

        return UserBlock::excludePeers(EligibilityPolicy::filterAdultAccounts($query, 'community_owner'), $viewer, 'communities.owner_id');
    }

    public function visible(int $viewer, bool $membersOnly = false): Builder
    {
        return $this->available($viewer)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('community_memberships')
                ->whereColumn('community_id', 'communities.id')->where('user_id', $viewer)->where('status', 'removed'))
            ->where(function (Builder $query) use ($viewer, $membersOnly): void {
                $query->whereExists(fn (Builder $membership) => $membership->selectRaw('1')->from('community_memberships')
                    ->whereColumn('community_id', 'communities.id')->where('user_id', $viewer)->where('status', 'active'));
                if (! $membersOnly) {
                    $query->orWhere('communities.visibility', 'public');
                }
            });
    }

    public function requireVisible(int $viewer, int $community, bool $membersOnly = false): void
    {
        abort_unless($this->visible($viewer, $membersOnly)->where('communities.id', $community)->exists(), 404);
    }

    public function membership(int $community, int $user): Builder
    {
        return DB::table('community_memberships')->where('community_id', $community)->where('user_id', $user);
    }

    public function role(int $community, int $user): ?string
    {
        return $this->membership($community, $user)->where('status', 'active')->value('role');
    }
}
