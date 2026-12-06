<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Modules\Feed\FeedPage;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Identity\UserProfile;
use App\Modules\Profiles\Interest;
use App\Modules\Profiles\ManageProfile;
use App\Modules\Profiles\NormalizeProfilePhoto;
use App\Modules\Profiles\ProfilePhoto;
use App\Modules\SocialGraph\SocialGraph;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProfileController
{
    public function __construct(private ManageProfile $profiles) {}

    public function show(Request $request): JsonResponse
    {
        return $this->profileResponse($request->user()->profile ?? new UserProfile);
    }

    public function update(Request $request): JsonResponse
    {
        if (is_string($request->input('username'))) {
            $request->merge(['username' => strtolower($request->input('username'))]);
        }

        $user = $request->user();
        $changes = $request->validate([
            'username' => ['sometimes', 'required', 'string', 'regex:/\A[a-z0-9_]{3,24}\z/', Rule::unique('user_profiles')->ignore($user->id, 'user_id')],
            'display_name' => ['sometimes', 'required', 'string', 'max:80'],
            'biography' => ['sometimes', 'nullable', 'string', 'max:500'],
            'visibility' => ['sometimes', 'required', Rule::in(['private', 'public'])],
            'show_interests' => ['sometimes', 'boolean:strict'],
            'is_discoverable' => ['sometimes', 'boolean:strict'],
            'allow_follows' => ['sometimes', 'boolean:strict'],
            'allow_connection_requests' => ['sometimes', 'boolean:strict'],
            'onboarding_goals' => ['sometimes', 'array', 'list', 'max:5'],
            'onboarding_goals.*' => ['required', 'string', 'distinct', Rule::in(UserProfile::ONBOARDING_GOALS)],
        ]);

        try {
            $profile = $this->profiles->update($user, function (UserProfile $profile, User $owner) use ($changes): UserProfile {
                $profile->fill($changes);
                if ($profile->isDirty('biography')) {
                    $profile->dating_bio_revision = (string) Str::uuid();
                }
                $profile->save();
                if (array_keys($changes) !== ['onboarding_goals']) {
                    $owner->forceFill(['onboarding_status' => $profile->missingRequiredFields() === [] ? 'complete' : 'pending'])->save();
                }

                return $profile;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! isset($changes['username'])) {
                throw $exception;
            }

            throw ValidationException::withMessages(['username' => 'The username has already been taken.']);
        }

        return $this->profileResponse($profile);
    }

    public function people(Request $request): JsonResponse
    {
        $input = $request->validate([
            'search' => ['sometimes', 'required', 'string', 'max:80'],
            'shared' => ['sometimes', 'boolean'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
        ]);
        $viewer = $request->user()->id;
        $query = DB::table('user_profiles as profile')
            ->join('users', 'users.id', '=', 'profile.user_id')
            ->where('profile.user_id', '<>', $viewer)->where('profile.visibility', 'public')
            ->where('profile.is_discoverable', true)->whereNotNull('profile.username')->whereNotNull('profile.display_name');
        EligibilityPolicy::filterAdultAccounts($query);
        UserBlock::excludePeers($query, $viewer, 'profile.user_id');

        if (isset($input['search'])) {
            $term = strtr(mb_strtolower(trim($input['search'])), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $handle = str_starts_with($term, '@');
            $query->where(function ($match) use ($term, $handle): void {
                $match->whereRaw("LOWER(profile.username) LIKE ? ESCAPE '!'", [($handle ? substr($term, 1) : $term).'%']);
                if (! $handle) {
                    $match->orWhereRaw("LOWER(profile.display_name) LIKE ? ESCAPE '!'", ['%'.$term.'%']);
                }
            });
        }
        if ($request->boolean('shared')) {
            $query->whereExists(fn ($inner) => $inner->from('profile_interest as other')
                ->join('profile_interest as mine', 'mine.interest_id', '=', 'other.interest_id')
                ->join('user_profiles as my_profile', 'my_profile.id', '=', 'mine.user_profile_id')
                ->where('my_profile.user_id', $viewer)->whereColumn('other.user_profile_id', 'profile.id')
                ->where('profile.show_interests', true)->selectRaw('1'));
        }

        $query->leftJoin('connections as directory_connection', fn ($join) => $join
            ->whereRaw('directory_connection.lower_user_id = LEAST(?, profile.user_id)', [$viewer])
            ->whereRaw('directory_connection.higher_user_id = GREATEST(?, profile.user_id)', [$viewer]));
        $page = app(FeedPage::class)->read(
            $query->select('profile.id', 'profile.user_id', 'profile.username', 'profile.display_name', 'profile.biography',
                'profile.allow_connection_requests', 'directory_connection.status as connection_status',
                'directory_connection.requester_id')
                ->selectRaw('EXISTS (SELECT 1 FROM profile_photos WHERE user_profile_id = profile.id) AS has_photo'),
            'profile.id', $viewer, 'people:'.hash('sha256', json_encode([$input['search'] ?? null, $request->boolean('shared')], JSON_THROW_ON_ERROR)),
            20, $input['cursor'] ?? null,
        );
        $shared = DB::table('profile_interest as other')
            ->join('user_profiles as peer_profile', 'peer_profile.id', '=', 'other.user_profile_id')
            ->join('profile_interest as mine', 'mine.interest_id', '=', 'other.interest_id')
            ->join('user_profiles as my_profile', 'my_profile.id', '=', 'mine.user_profile_id')
            ->join('interests', 'interests.id', '=', 'other.interest_id')
            ->whereIn('peer_profile.id', $page['items']->pluck('id'))->where('peer_profile.show_interests', true)
            ->where('my_profile.user_id', $viewer)->where('interests.active', true)
            ->orderBy('interests.name')->get(['peer_profile.id as profile_id', 'interests.name'])->groupBy('profile_id');
        $page['items'] = $page['items']->map(fn (object $row): array => [
            'id' => $row->id, 'user_id' => $row->user_id, 'username' => $row->username,
            'display_name' => $row->display_name,
            'biography' => $row->biography === null ? null : mb_substr($row->biography, 0, 120),
            'photo_path' => $row->has_photo ? '/api/v1/profiles/'.$row->username.'/photo' : null,
            'shared_interests' => $shared->get($row->id, collect())->pluck('name')->take(3)->values(),
            'can_request_connection' => (bool) $row->allow_connection_requests,
            'connection' => match (true) {
                $row->connection_status === 'accepted' => 'connected',
                $row->connection_status === 'pending' && (int) $row->requester_id === $viewer => 'outgoing_pending',
                $row->connection_status === 'pending' => 'incoming_pending',
                default => 'none',
            },
        ]);

        return ApiResponse::success($page)->header('Cache-Control', 'no-store');
    }

    public function publicShow(Request $request, string $username): JsonResponse
    {
        return $this->profileResponse($this->profiles->publicProfile($request->user(), $username), public: true);
    }

    public function connectionShow(Request $request, User $peer, SocialGraph $graph): JsonResponse
    {
        $viewer = $request->user();
        abort_unless(
            $graph->connections($viewer->id, 'accepted')->where('edges.user_id', $peer->id)->exists()
            || $graph->connections($viewer->id, 'pending')->where('edges.user_id', $peer->id)->exists(),
            404,
        );

        $profile = $peer->profile()->first();
        abort_if($profile === null || $profile->missingRequiredFields() !== [], 404);
        if ($profile->visibility !== 'public') {
            return ApiResponse::success(['visibility' => 'private'])->header('Cache-Control', 'no-store');
        }

        return $this->publicShow($request, $profile->username);
    }

    public function catalog(): JsonResponse
    {
        return ApiResponse::success(Interest::query()->where('active', true)->orderBy('name')->get(['id', 'slug', 'name']));
    }

    public function updateInterests(Request $request): JsonResponse
    {
        $input = $request->validate([
            'interest_ids' => ['present', 'array', 'list', 'max:30'],
            'interest_ids.*' => ['required', 'integer', 'distinct', Rule::exists('interests', 'id')],
        ]);

        $selected = $this->profiles->update($request->user(), function (UserProfile $profile, User $owner) use ($input) {
            Interest::requireSelectable($profile->interests(), $input['interest_ids']);
            $changes = $profile->interests()->sync($input['interest_ids']);
            if ($changes['attached'] !== [] || $changes['detached'] !== []) {
                $profile->forceFill(['dating_interests_revision' => (string) Str::uuid()])->save();
            }
            if ($changes['detached'] !== [] && ($dating = $owner->datingProfile)) {
                $dating->forceFill(['main_interest_ids' => array_values(array_intersect(
                    $dating->main_interest_ids ?? [], $input['interest_ids'],
                ))])->save();
            }

            return $this->selectedInterests($profile);
        });

        return ApiResponse::success($selected)->header('Cache-Control', 'no-store');
    }

    public function uploadPhoto(Request $request, NormalizeProfilePhoto $normalizer): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048']]);
        $photo = $normalizer->encode($request->file('photo'));

        $profile = $this->profiles->update($request->user(), function (UserProfile $profile) use ($photo): UserProfile {
            $profile->photo()->updateOrCreate([], $photo);
            $profile->forceFill(['dating_photo_revision' => (string) Str::uuid()])->save();

            return $profile;
        });

        return $this->profileResponse($profile);
    }

    public function deletePhoto(Request $request): Response
    {
        $this->profiles->update($request->user(), function (UserProfile $profile): void {
            if ($profile->photo()->delete()) {
                $profile->forceFill(['dating_photo_revision' => (string) Str::uuid()])->save();
            }
        });

        return response()->noContent();
    }

    public function ownPhoto(Request $request): Response
    {
        $revision = $request->query('r');
        abort_if($revision !== null && (! is_string($revision) || ($revision !== 'initial' && ! Str::isUuid($revision))), 404);
        $photo = ProfilePhoto::query()
            ->join('user_profiles', 'user_profiles.id', '=', 'profile_photos.user_profile_id')
            ->where('user_profiles.user_id', $request->user()->id)
            ->when($revision !== null, fn ($query) => $query->where('user_profiles.dating_photo_revision', $revision))
            ->select('profile_photos.*')->first();

        return $this->photoResponse($photo);
    }

    public function publicPhoto(Request $request, string $username): Response
    {
        return $this->photoResponse($this->profiles->publicProfile($request->user(), $username)->photo);
    }

    private function photoResponse(?ProfilePhoto $photo): Response
    {
        abort_if($photo === null, 404);

        return response($photo->contents, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function profileResponse(UserProfile $profile, bool $public = false): JsonResponse
    {
        $profile->load('photo:user_profile_id,mime_type,width,height,size_bytes');
        $photo = $profile->photo;
        $fields = [
            'user_id' => $profile->user_id,
            'username' => $profile->username,
            'display_name' => $profile->display_name,
            'biography' => $profile->biography,
            'photo' => $photo ? [
                'mime_type' => $photo->mime_type,
                'width' => $photo->width,
                'height' => $photo->height,
                'size_bytes' => $photo->size_bytes,
                'path' => $public ? '/api/v1/profiles/'.$profile->username.'/photo' : '/api/v1/me/profile/photo',
            ] : null,
        ];

        if (! $public) {
            $fields['onboarding_goals'] = $profile->onboarding_goals;
            $fields['visibility'] = $profile->visibility;
            $fields['show_interests'] = $profile->show_interests;
            $fields['is_discoverable'] = $profile->is_discoverable;
            $fields['allow_follows'] = $profile->allow_follows;
            $fields['allow_connection_requests'] = $profile->allow_connection_requests;
            $fields['profile_complete'] = $profile->missingRequiredFields() === [];
        }

        if (! $public || $profile->show_interests) {
            $fields['interests'] = $this->selectedInterests($profile);
        }

        return ApiResponse::success($fields)->header('Cache-Control', 'no-store');
    }

    private function selectedInterests(UserProfile $profile): array
    {
        return $profile->interests()->get(['interests.id', 'slug', 'name'])
            ->map->only(['id', 'slug', 'name'])->all();
    }
}
