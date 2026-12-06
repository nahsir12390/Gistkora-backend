<?php

namespace App\Modules\Dating;

use App\Http\Responses\ApiException;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DatingProfileSources
{
    public function ownerPreview(User $owner, DatingProfile $dating): array
    {
        $main = $owner->profile;
        $photo = $main?->photo()->exists() ?? false;

        return [
            'photo_revision' => $photo ? $main->dating_photo_revision : null,
            'photo_path' => $photo ? '/api/v1/me/profile/photo?r='.$main->dating_photo_revision : null,
            'bio_revision' => filled($main?->biography) ? $main->dating_bio_revision : null,
            'biography' => $main?->biography,
            'interests_revision' => $main?->dating_interests_revision,
            'interests' => $main?->interests()->where('active', true)->get(['interests.id', 'interests.name'])->all() ?? [],
            'photo_selected' => $photo && $dating->main_photo_revision === $main->dating_photo_revision,
            'bio_selected' => filled($main?->biography) && $dating->main_bio_revision === $main->dating_bio_revision,
            'interest_ids' => $dating->main_interest_ids ?? [],
        ];
    }

    public function apply(User $owner, DatingProfile $dating, array $input): void
    {
        $main = $owner->profile;
        foreach (['photo' => 'dating_photo_revision', 'bio' => 'dating_bio_revision'] as $field => $revision) {
            $key = $field.'_revision';
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($value !== null) {
                $available = $field === 'photo' ? $main?->photo()->exists() : filled($main?->biography);
                $this->requireCurrent($available && $main?->{$revision} === $value);
                if ($field === 'photo' && DB::table('dating_photos')->where('dating_profile_id', $dating->id)->exists()) {
                    throw new ApiException(409, 'dating_photo_override_exists', 'Remove your dating-only photo before sharing your main photo.');
                }
            }
            $column = 'main_'.$field.'_revision';
            if ($field === 'photo' && $dating->{$column} !== $value) {
                $dating->main_photo_grant = $value === null ? null : (string) Str::uuid();
            }
            $dating->{$column} = $value;
            if ($field === 'bio' && $value !== null) {
                $dating->share_biography = false;
            }
        }
        if (array_key_exists('interest_ids', $input)) {
            $ids = $input['interest_ids'];
            if ($ids !== []) {
                $this->requireCurrent($main !== null && $main->dating_interests_revision === ($input['interests_revision'] ?? null)
                    && $main->interests()->where('active', true)->whereIn('interests.id', $ids)->count() === count($ids));
            }
            $dating->main_interest_ids = $ids;
        }
    }

    public function selectCard(Builder $query): Builder
    {
        return $query
            ->selectRaw('EXISTS (SELECT 1 FROM dating_photos WHERE dating_profile_id = dating_profiles.id) AS has_photo')
            ->selectRaw('CASE WHEN dating_profiles.main_photo_revision = dating_identity.dating_photo_revision
                AND EXISTS (SELECT 1 FROM profile_photos WHERE user_profile_id = dating_identity.id)
                THEN dating_profiles.main_photo_grant END AS main_photo_grant')
            ->selectRaw('CASE WHEN dating_profiles.main_bio_revision = dating_identity.dating_bio_revision
                THEN dating_identity.biography END AS main_biography')
            ->addSelect('dating_profiles.main_interest_ids');
    }

    public function photoPath(object $row, string $path): ?string
    {
        return $row->main_photo_grant !== null
            ? $path.'?source='.$row->main_photo_grant
            : ($row->has_photo ? $path : null);
    }

    public function photo(Builder $query, string $candidate, ?string $grant): ?string
    {
        $query->where('dating_profiles.id', $candidate);
        if ($grant === null) {
            return $query->join('dating_photos', 'dating_photos.dating_profile_id', '=', 'dating_profiles.id')
                ->select('dating_photos.encoded_photo')->first()?->encoded_photo;
        }

        $bytes = $query->join('user_profiles as source_profile', 'source_profile.user_id', '=', 'dating_profiles.user_id')
            ->join('profile_photos as source_photo', 'source_photo.user_profile_id', '=', 'source_profile.id')
            ->where('dating_profiles.main_photo_grant', $grant)
            ->whereColumn('dating_profiles.main_photo_revision', 'source_profile.dating_photo_revision')
            ->select('source_photo.contents')->first()?->contents;

        return $bytes === null || DB::connection()->getDriverName() === 'pgsql' ? $bytes : base64_encode($bytes);
    }

    public function interests(Collection $rows): Collection
    {
        $ids = $rows->flatMap(fn (object $row) => $this->interestIds($row))->unique()->values();

        return $ids->isEmpty() ? collect() : DB::table('interests')->where('active', true)
            ->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');
    }

    public function interestIds(object $row): array
    {
        return json_decode($row->main_interest_ids ?? '[]', true) ?? [];
    }

    private function requireCurrent(bool $valid): void
    {
        if (! $valid) {
            throw new ApiException(409, 'dating_source_changed', 'Your main profile changed. Reopen Dating settings to review what you want to share.');
        }
    }
}
