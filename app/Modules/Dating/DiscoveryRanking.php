<?php

namespace App\Modules\Dating;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DiscoveryRanking
{
    public function weights(): array
    {
        return config('dating.weights');
    }

    public function apply(Builder $query): Builder
    {
        $weights = $this->weights();
        $overlap = DB::table('dating_preference_interest as mine')
            ->join('dating_preference_interest as theirs', 'theirs.interest_id', '=', 'mine.interest_id')
            ->whereColumn('mine.dating_preference_id', 'viewer_preferences.id')
            ->whereColumn('theirs.dating_preference_id', 'candidate_preferences.id')
            ->selectRaw('COUNT(*)');

        return $query->selectRaw(
            'CASE WHEN dating_profiles.dating_intention_id = viewer.dating_intention_id THEN ? ELSE 0 END + ('.$overlap->toSql().') * ? AS score',
            [$weights['same_intention'], $weights['shared_interest']],
        );
    }

    public function compatible(Builder $query): Builder
    {
        return $query
            ->leftJoin('dating_preferences as viewer_preferences', 'viewer_preferences.dating_profile_id', '=', 'viewer.id')
            ->leftJoin('dating_preferences as candidate_preferences', 'candidate_preferences.dating_profile_id', '=', 'dating_profiles.id')
            ->where(fn (Builder $filter) => $filter->whereNull('viewer_preferences.dating_intention_id')
                ->orWhereColumn('viewer_preferences.dating_intention_id', 'dating_profiles.dating_intention_id'))
            ->where(fn (Builder $filter) => $filter->whereNull('candidate_preferences.dating_intention_id')
                ->orWhereColumn('candidate_preferences.dating_intention_id', 'viewer.dating_intention_id'));
    }
}
