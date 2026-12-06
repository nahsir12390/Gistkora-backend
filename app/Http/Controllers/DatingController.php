<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiException;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Modules\Dating\DatingAccess;
use App\Modules\Dating\DatingIntention;
use App\Modules\Dating\DatingPreference;
use App\Modules\Dating\DatingProfile;
use App\Modules\Dating\DatingProfileSources;
use App\Modules\Dating\ManageDating;
use App\Modules\Profiles\Interest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class DatingController
{
    private const STATES = ['Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno', 'Cross River', 'Delta', 'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT', 'Gombe', 'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi', 'Kwara', 'Lagos', 'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto', 'Taraba', 'Yobe', 'Zamfara'];

    public function __construct(private ManageDating $dating, private DatingAccess $access, private DatingProfileSources $sources) {}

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
        return $this->profileResponse($request->user()->datingProfile ?? new DatingProfile, $request->user());
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $input = $request->validate([
            'birth_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:'.now()->subYears(18)->toDateString(), 'after_or_equal:'.now()->subYears(120)->toDateString()],
            'location' => ['sometimes', 'required', 'string', 'max:80', function ($attribute, $value, $fail) {
                $parts = explode(',', $value);
                if (count($parts) !== 2 || blank(trim($parts[0])) || mb_strlen(trim($parts[0])) > 50 || ! in_array(trim($parts[1]), self::STATES, true)) {
                    $fail('Enter a city or town and a valid Nigerian state or FCT.');
                }
            }],
            'main_sources' => ['sometimes', 'array:photo_revision,bio_revision,interests_revision,interest_ids'],
            'main_sources.photo_revision' => ['nullable', 'string', 'max:36'],
            'main_sources.bio_revision' => ['nullable', 'string', 'max:36'],
            'main_sources.interests_revision' => ['nullable', 'string', 'max:36'],
            'main_sources.interest_ids' => ['array', 'list', 'max:30'],
            'main_sources.interest_ids.*' => ['required', 'integer', 'distinct'],
            'activate' => ['sometimes', 'accepted'],
            'use_main_display_name' => ['sometimes', 'boolean:strict'],
            'previewed_display_name' => [Rule::requiredIf($request->input('use_main_display_name') === true), 'string', 'max:80'],
            'dating_display_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'share_biography' => ['sometimes', 'boolean:strict'],
            'biography' => ['sometimes', 'nullable', 'string', 'max:500'],
            'dating_intention_id' => ['sometimes', 'nullable', 'integer', Rule::exists('dating_intentions', 'id')],
            'visibility' => ['sometimes', 'required', Rule::in(['hidden', 'discoverable'])],
        ]);
        $profile = $this->dating->update($request->user(), function (DatingProfile $profile, User $owner) use ($input): DatingProfile {
            if (($input['use_main_display_name'] ?? false) === true) {
                abort_unless($owner->canAccessAdultFeatures(), 403);
                if ($owner->profile()->value('display_name') !== $input['previewed_display_name']) {
                    throw new ApiException(409, 'dating_preview_changed', 'Your display name changed. Reload setup to review it.');
                }
            }
            $activate = isset($input['activate']);
            if ($activate) {
                abort_unless($owner->canAccessAdultFeatures(), 403);
                if ($profile->participation !== 'opted_out' || ($input['use_main_display_name'] ?? false) !== true) {
                    throw new ApiException(409, 'dating_setup_changed', 'Reload Dating Mode to review the current setup.');
                }
                $profile->participation = 'active';
            }
            if (($input['visibility'] ?? null) === 'discoverable') {
                abort_unless($owner->canAccessAdultFeatures(), 403);
                if ($profile->participation === 'opted_out') {
                    throw new ApiException(409, 'dating_opt_in_required', 'Opt in before changing dating visibility.');
                }
            }
            if (isset($input['birth_date'])) {
                if ($owner->dating_birth_date !== null && (string) $owner->dating_birth_date !== $input['birth_date']) {
                    throw new ApiException(409, 'birth_date_locked', 'Contact support to correct your date of birth.');
                }
                $owner->dating_birth_date = $input['birth_date'];
            }
            if (isset($input['location'])) {
                $owner->dating_location = implode(', ', array_map('trim', explode(',', $input['location'])));
            }
            $owner->save();
            $sourceInput = $input['main_sources'] ?? [];
            unset($input['birth_date'], $input['location'], $input['activate'], $input['previewed_display_name'], $input['main_sources']);
            $profile->fill($input);
            if ($sourceInput !== []) {
                abort_unless($owner->canAccessAdultFeatures() && $profile->participation !== 'opted_out', 403);
                $this->sources->apply($owner, $profile, $sourceInput);
            }
            if ($activate && $this->missingFields($profile, $owner) !== []) {
                throw new ApiException(422, 'dating_setup_incomplete', 'Complete the required dating details before activating.');
            }
            $profile->save();

            return $profile;
        });

        return $this->profileResponse($profile, $request->user()->refresh());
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
            'location_preference' => ['nullable', 'string', Rule::in(self::STATES)],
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
            'profile_complete' => $this->missingFields($profile, $user) === [],
            'missing_required_fields' => $this->missingFields($profile, $user),
            'eligible_for_future_discovery' => $this->access->ready($user, $profile),
            'matching_available' => config('dating.matching_enabled') && $this->access->ready($user, $profile),
            'discovery_available' => config('dating.discovery_enabled') && $this->access->ready($user, $profile),
        ])->header('Cache-Control', 'no-store');
    }

    private function profileResponse(DatingProfile $profile, User $owner): JsonResponse
    {
        return ApiResponse::success([
            'photo_path' => $profile->exists && DB::table('dating_photos')
                ->where('dating_profile_id', $profile->id)->exists() ? '/api/v1/me/dating/photo' : null,
            'birth_date' => $owner->dating_birth_date,
            'location' => $owner->dating_location,
            'age' => $owner->dating_birth_date ? Carbon::parse($owner->dating_birth_date)->age : null,
            'dating_display_name' => $profile->dating_display_name,
            'main_sources' => $this->sources->ownerPreview($owner, $profile),
            'main_display_name' => $owner->profile()->value('display_name'),
            'use_main_display_name' => (bool) $profile->use_main_display_name,
            'share_biography' => (bool) $profile->share_biography,
            'biography' => $profile->biography,
            'dating_intention_id' => $profile->dating_intention_id,
            'visibility' => $profile->visibility,
            'profile_complete' => $this->missingFields($profile, $owner) === [],
        ])->header('Cache-Control', 'no-store');
    }

    private function missingFields(DatingProfile $profile, User $owner): array
    {
        return array_merge($profile->missingFields(), array_keys(array_filter([
            'birth_date' => $owner->dating_birth_date === null || $owner->dating_birth_date > now()->subYears(18)->toDateString(),
            'location' => blank($owner->dating_location),
        ])));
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
