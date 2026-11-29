<?php

namespace App\Modules\Identity;

use App\Http\Responses\ApiException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AdultEligibility
{
    public const MINIMUM_AGE = 18;

    public const POLICY_VERSION = 'age-declaration-v1';

    public function declare(User $user, bool $isAdult, string $policyVersion): User
    {
        if ($policyVersion !== self::POLICY_VERSION) {
            throw new ApiException(409, 'age_policy_changed', 'Reload the age declaration before continuing.');
        }

        return DB::transaction(function () use ($user, $isAdult, $policyVersion): User {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($owner->isActive(), 403);

            $previous = $owner->adultEligibilityStatus();
            if ($isAdult && EligibilityPolicy::restrictedByAge($owner)) {
                throw new ApiException(409, 'age_review_required', 'This declaration requires independent review.');
            }
            $declaration = $isAdult ? 'self_declared_adult' : 'underage';
            if ($owner->age_declaration === $declaration && $owner->age_policy_version === $policyVersion) {
                return $owner;
            }

            $next = $isAdult ? ($previous === 'verified' ? 'verified' : 'review_required') : 'rejected';
            $declaredAt = now();
            $owner->forceFill([
                'adult_eligibility_status' => $next,
                'age_declaration' => $declaration,
                'age_declared_at' => $declaredAt,
                'age_policy_version' => $policyVersion,
            ])->save();
            DB::table('adult_eligibility_events')->insert([
                'user_id' => $owner->id,
                'actor_user_id' => $owner->id,
                'from_status' => $previous,
                'to_status' => $next,
                'reason' => $isAdult ? 'self_declared_adult' : 'self_declared_underage',
                'policy_version' => $policyVersion,
                'created_at' => $declaredAt,
            ]);

            return $owner;
        }, attempts: 3);
    }
}
