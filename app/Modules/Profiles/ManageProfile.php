<?php

namespace App\Modules\Profiles;

use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Identity\UserProfile;
use App\Modules\SocialGraph\UserBlock;
use Closure;
use Illuminate\Support\Facades\DB;

final class ManageProfile
{
    public function update(User $user, Closure $change): mixed
    {
        return DB::transaction(function () use ($user, $change): mixed {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(EligibilityPolicy::canUseAccount($owner), 403);

            return $change($owner->profile()->firstOrCreate(), $owner);
        }, attempts: 3);
    }

    public function publicProfile(User $viewer, string $username): UserProfile
    {
        $profile = UserProfile::query()->with('user:id,account_status,adult_eligibility_status,age_declaration,age_policy_version,age_declared_at')
            ->where('username', strtolower($username))->where('visibility', 'public')->firstOrFail();

        abort_unless($profile->missingRequiredFields() === []
            && $profile->user->canAccessAdultFeatures()
            && ! UserBlock::between($viewer->id, $profile->user_id), 404);

        return $profile;
    }
}
