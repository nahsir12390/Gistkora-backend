<?php

namespace App\Modules\Dating;

use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DatingAccess
{
    public function ready(User $user, DatingProfile $profile): bool
    {
        return $user->canAccessAdultFeatures()
            && $profile->participation === 'active'
            && $profile->visibility === 'discoverable'
            && $profile->missingFields() === [];
    }

    public function allowsDiscoveryBetween(User $viewer, User $target): bool
    {
        if ($viewer->id === $target->id) {
            return false;
        }

        return $this->eligibleProfiles()->where('dating_profiles.user_id', $viewer->id)->exists()
            && $this->eligibleCandidates($viewer->id)->where('dating_profiles.user_id', $target->id)->exists();
    }

    public function eligibleProfiles(): Builder
    {
        return EligibilityPolicy::filterAdultAccounts(DB::table('dating_profiles')->join('users', 'users.id', '=', 'dating_profiles.user_id'))
            ->where('dating_profiles.participation', 'active')
            ->where('dating_profiles.visibility', 'discoverable')
            ->whereNotNull('dating_profiles.dating_intention_id')
            ->whereRaw("dating_profiles.biography REGEXP '[^[:space:]]'");
    }

    public function eligibleCandidates(int $viewer): Builder
    {
        return UserBlock::excludePeers(
            $this->eligibleProfiles()->where('dating_profiles.user_id', '<>', $viewer),
            $viewer,
            'dating_profiles.user_id',
        );
    }
}
