<?php

namespace App\Modules\Dating;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use Closure;
use Illuminate\Support\Facades\DB;

final class ManageDating
{
    public function update(User $user, Closure $change): mixed
    {
        return $this->withOwner($user, fn (User $owner) => $change($owner->datingProfile()->firstOrCreate(), $owner));
    }

    public function participation(User $user, bool $optIn): DatingProfile
    {
        return $this->withOwner($user, function (User $owner) use ($optIn): DatingProfile {
            if ($optIn) {
                abort_unless($owner->canAccessAdultFeatures(), 403);
            }

            $profile = $owner->datingProfile ?? new DatingProfile;
            if ($optIn && $profile->participation === 'opted_out') {
                $profile->participation = 'active';
                $owner->datingProfile()->save($profile);
            } elseif (! $optIn && $profile->exists) {
                $profile->forceFill([
                    'participation' => 'opted_out', 'visibility' => 'hidden',
                    'main_photo_revision' => null, 'main_photo_grant' => null,
                    'main_bio_revision' => null, 'main_interest_ids' => null,
                ])->save();
            }

            return $profile;
        });
    }

    public function pause(User $user, bool $paused): DatingProfile
    {
        return $this->withOwner($user, function (User $owner) use ($paused): DatingProfile {
            $profile = $owner->datingProfile;
            if ($profile === null || $profile->participation === 'opted_out') {
                throw new ApiException(409, 'dating_opt_in_required', 'Opt in before changing your pause settings.');
            }
            abort_unless($paused || $owner->canAccessAdultFeatures(), 403);
            $profile->update(['participation' => $paused ? 'paused' : 'active']);

            return $profile;
        });
    }

    public function delete(User $user): void
    {
        $this->withOwner($user, fn (User $owner) => $owner->datingProfile()->delete());
    }

    private function withOwner(User $user, Closure $operation): mixed
    {
        return DB::transaction(function () use ($user, $operation): mixed {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(EligibilityPolicy::canUseAccount($owner), 403);

            return $operation($owner);
        }, attempts: 3);
    }
}
