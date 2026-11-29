<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiException;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Modules\Dating\DatingAccess;
use App\Modules\Dating\DatingIntention;
use App\Modules\Dating\DatingPreference;
use App\Modules\Dating\DatingProfile;
use App\Modules\Dating\ManageDating;
use App\Modules\Profiles\Interest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class DatingController
{
    public function __construct(private ManageDating $dating, private DatingAccess $access) {}

    public function status(Request $request): JsonResponse
    {
        return $this->statusResponse($request->user(), $request->user()->datingProfile ?? new DatingProfile);
    }

    public function participation(Request $request): JsonResponse
    {
        $input = $request->validate(['opted_in' => ['required', 'boolean:strict']]);
        $user = $request->user();

        return $this->statusResponse($user->refresh(), $this->dating->participation($user, $input['opted_in']));
    }

    public function pause(Request $request): JsonResponse
    {
        $input = $request->validate(['paused' => ['required', 'boolean:strict']]);
        $user = $request->user();

        return $this->statusResponse($user->refresh(), $this->dating->pause($user, $input['paused']));
    }

    public function profile(Request $request): JsonResponse
    {
        return $this->profileResponse($request->user()->datingProfile ?? new DatingProfile);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $input = $request->validate([
            'biography' => ['sometimes', 'nullable', 'string', 'max:500'],
            'dating_intention_id' => ['sometimes', 'nullable', 'integer', Rule::exists('dating_intentions', 'id')],
            'visibility' => ['sometimes', 'required', Rule::in(['hidden', 'discoverable'])],
        ]);
        $profile = $this->dating->update($request->user(), function (DatingProfile $profile, User $owner) use ($input): DatingProfile {
            if (($input['visibility'] ?? null) === 'discoverable') {
                abort_unless($owner->canAccessAdultFeatures(), 403);
                if ($profile->participation === 'opted_out') {
                    throw new ApiException(409, 'dating_opt_in_required', 'Opt in before changing dating visibility.');
                }
            }
            $profile->update($input);

            return $profile;
        });

        return $this->profileResponse($profile);
    }

    public function deleteProfile(Request $request): Response
    {
        $this->dating->delete($request->user());

        return response()->noContent();
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->preferenceResponse($request->user()->datingProfile?->preferences);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $input = $request->validate([
            'min_age' => ['required_with:max_age', 'nullable', 'integer', 'between:18,120'],
            'max_age' => ['required_with:min_age', 'nullable', 'integer', 'between:18,120', 'gte:min_age'],
            'location_preference' => ['nullable', 'string', 'max:80'],
            'dating_intention_id' => ['nullable', 'integer', Rule::exists('dating_intentions', 'id')],
            'interest_ids' => ['sometimes', 'array', 'list', 'max:30'],
            'interest_ids.*' => ['required', 'integer', 'distinct', Rule::exists('interests', 'id')],
        ]);
        $preferences = $this->dating->update($request->user(), function (DatingProfile $profile) use ($input): DatingPreference {
            $preferences = $profile->preferences()->updateOrCreate([], [
                'min_age' => $input['min_age'] ?? null,
                'max_age' => $input['max_age'] ?? null,
                'location_preference' => $input['location_preference'] ?? null,
                'dating_intention_id' => $input['dating_intention_id'] ?? null,
            ]);
            Interest::requireSelectable($preferences->interests(), $input['interest_ids'] ?? []);
            $preferences->interests()->sync($input['interest_ids'] ?? []);

            return $preferences;
        });

        return $this->preferenceResponse($preferences);
    }

    public function intentions(): JsonResponse
    {
        return ApiResponse::success(DatingIntention::query()->orderBy('id')->get(['id', 'slug', 'name']));
    }

    private function statusResponse(User $user, DatingProfile $profile): JsonResponse
    {
        return ApiResponse::success([
            'participation' => $profile->participation,
            'visibility' => $profile->visibility,
            'profile_complete' => $profile->missingFields() === [],
            'missing_required_fields' => $profile->missingFields(),
            'eligible_for_future_discovery' => $this->access->ready($user, $profile),
            'discovery_available' => config('dating.discovery_enabled') && $this->access->ready($user, $profile),
        ])->header('Cache-Control', 'no-store');
    }

    private function profileResponse(DatingProfile $profile): JsonResponse
    {
        return ApiResponse::success([
            'biography' => $profile->biography,
            'dating_intention_id' => $profile->dating_intention_id,
            'visibility' => $profile->visibility,
            'profile_complete' => $profile->missingFields() === [],
        ])->header('Cache-Control', 'no-store');
    }

    private function preferenceResponse(?DatingPreference $preferences): JsonResponse
    {
        return ApiResponse::success([
            'min_age' => $preferences?->min_age,
            'max_age' => $preferences?->max_age,
            'location_preference' => $preferences?->location_preference,
            'dating_intention_id' => $preferences?->dating_intention_id,
            'interest_ids' => $preferences?->interests()->orderBy('interests.id')->pluck('interests.id')->all() ?? [],
        ])->header('Cache-Control', 'no-store');
    }
}
