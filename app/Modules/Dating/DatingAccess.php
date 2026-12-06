<?php

namespace App\Modules\Dating;

use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DatingAccess
{
    public function ready(User $user, DatingProfile $profile): bool
    {
        return $user->canAccessAdultFeatures()
            && $profile->participation === 'active'
            && $profile->visibility === 'discoverable'
            && $profile->missingFields() === []
            && $user->dating_birth_date !== null
            && $user->dating_birth_date <= now()->subYears(18)->toDateString()
            && filled($user->dating_location);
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
            ->whereNotNull('users.dating_birth_date')
            ->where('users.dating_birth_date', '<=', now()->subYears(18)->toDateString())
            ->whereNotNull('users.dating_location')
            ->where('users.dating_location', '<>', '')
            ->whereNotNull('dating_profiles.dating_intention_id')
            ->where(fn (Builder $query) => $query
                ->where('dating_profiles.use_main_display_name', true)
                ->orWhereRaw(DB::connection()->getDriverName() === 'pgsql'
                    ? "dating_profiles.biography ~ '[^[:space:]]'"
                    : "dating_profiles.biography REGEXP '[^[:space:]]'"));
    }

    public function eligibleCandidates(int $viewer): Builder
    {
        $owner = User::query()->findOrFail($viewer);
        $preferences = $owner->datingProfile?->preferences;
        $query = UserBlock::excludePeers(
            $this->eligibleProfiles()->where('dating_profiles.user_id', '<>', $viewer),
            $viewer,
            'dating_profiles.user_id',
        );
        if ($preferences?->min_age !== null && $preferences?->max_age !== null) {
            $query->where('users.dating_birth_date', '<=', now()->subYears($preferences->min_age)->toDateString())
                ->where('users.dating_birth_date', '>', now()->subYears($preferences->max_age + 1)->toDateString());
        }
        if (filled($preferences?->location_preference)) {
            $state = DB::connection()->getDriverName() === 'pgsql'
                ? "REGEXP_REPLACE(users.dating_location, '^.*,', '')"
                : "SUBSTRING_INDEX(users.dating_location, ',', -1)";
            $query->whereRaw("LOWER(TRIM($state)) = ?", [mb_strtolower(trim($preferences->location_preference))]);
        }
        if ($owner->dating_birth_date === null) {
            return $query->whereRaw('1 = 0');
        }
        $age = Carbon::parse($owner->dating_birth_date)->age;

        return $query->whereNotExists(function (Builder $q) use ($age, $owner) {
            $q->selectRaw('1')->from('dating_preferences as reciprocal')
                ->whereColumn('reciprocal.dating_profile_id', 'dating_profiles.id')
                ->where(function (Builder $q) use ($age, $owner) {
                    $q->where('reciprocal.min_age', '>', $age)->orWhere('reciprocal.max_age', '<', $age)
                        ->orWhere(function (Builder $q) use ($owner) {
                            $q->whereNotNull('reciprocal.location_preference')
                                ->whereRaw('LOWER(reciprocal.location_preference) <> ?', [mb_strtolower(trim(last(explode(',', $owner->dating_location ?? ''))))]);
                        });
                });
        });
    }
}
