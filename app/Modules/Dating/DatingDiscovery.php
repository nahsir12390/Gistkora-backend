<?php

namespace App\Modules\Dating;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DatingDiscovery
{
    public function __construct(
        private DatingAccess $access,
        private DiscoveryRanking $ranking,
        private DiscoveryCursor $cursor,
    ) {}

    public function page(int $viewer, int $size, ?string $encodedCursor): array
    {
        $query = DB::query()->fromSub($this->candidates($viewer), 'ranked');
        if ($encodedCursor !== null) {
            $position = $this->cursor->decode($viewer, $encodedCursor);
            $query->where(fn (Builder $after) => $after->where('score', '<', $position['score'])
                ->orWhere(fn (Builder $tie) => $tie->where('score', $position['score'])->where('id', '>', $position['id'])));
        }

        $rows = $query->orderByDesc('score')->orderBy('id')->limit($size + 1)->get();
        $items = $rows->take($size);
        $last = $items->last();

        return [
            'items' => $items->map($this->serialize(...))->all(),
            'next_cursor' => $rows->count() > $size ? $this->cursor->encode($viewer, (int) $last->score, $last->id) : null,
        ];
    }

    public function detail(int $viewer, string $candidate): array
    {
        $row = $this->candidates($viewer)->where('dating_profiles.id', $candidate)->first();
        abort_if($row === null, 404);

        return $this->serialize($row);
    }

    public function candidatePhoto(int $viewer, string $candidate): string
    {
        $encoded = $this->candidates($viewer)->where('dating_profiles.id', $candidate)
            ->join('dating_photos', 'dating_photos.dating_profile_id', '=', 'dating_profiles.id')
            ->addSelect('dating_photos.encoded_photo')->first()?->encoded_photo;
        abort_if($encoded === null, 404);

        return $encoded;
    }

    public function safetyTarget(int $viewer, string $candidate): int
    {
        $target = $this->candidates($viewer)->where('dating_profiles.id', $candidate)
            ->addSelect('dating_profiles.user_id as safety_user_id')->first()?->safety_user_id;
        abort_if($target === null, 404);

        return (int) $target;
    }

    private function candidates(int $viewer): Builder
    {
        $query = $this->compatibleCandidates($viewer)
            ->join('dating_intentions as intention', 'intention.id', '=', 'dating_profiles.dating_intention_id')
            ->select('dating_profiles.id', 'intention.slug', 'intention.name', 'users.dating_birth_date', 'users.dating_location', 'dating_profiles.dating_display_name', 'dating_profiles.share_biography', 'dating_profiles.biography');

        $query->selectRaw('EXISTS (SELECT 1 FROM dating_photos WHERE dating_profile_id = dating_profiles.id) AS has_photo');

        return $this->ranking->apply($query
            ->whereNotExists(fn (Builder $interaction) => $interaction->selectRaw('1')->from('dating_interactions')
                ->where('actor_id', $viewer)->whereColumn('target_id', 'dating_profiles.user_id')->where('active_slot', 1)
                ->where(fn (Builder $active) => $active->where('type', 'like')->orWhere('suppressed_until', '>', now())))
            ->whereNotExists(fn (Builder $match) => $match->selectRaw('1')->from('dating_matches')
                ->whereRaw('lower_user_id = LEAST(?, dating_profiles.user_id)', [$viewer])
                ->whereRaw('higher_user_id = GREATEST(?, dating_profiles.user_id)', [$viewer])));
    }

    public function compatibleCandidates(int $viewer): Builder
    {
        abort_unless($this->access->eligibleProfiles()->where('dating_profiles.user_id', $viewer)->exists(), 403);

        // Recheck requester readiness in the same statement that reads candidates.
        $requester = $this->access->eligibleProfiles()->where('dating_profiles.user_id', $viewer)
            ->select('dating_profiles.id', 'dating_profiles.dating_intention_id');

        return $this->ranking->compatible($this->access->eligibleCandidates($viewer)->crossJoinSub($requester, 'viewer'));
    }

    private function serialize(object $row): array
    {
        return [
            'id' => $row->id,
            'photo_path' => $row->has_photo ? '/api/v1/dating/discover/'.$row->id.'/photo' : null,
            'display_name' => $row->dating_display_name,
            'biography' => $row->share_biography ? $row->biography : null,
            'age' => Carbon::parse($row->dating_birth_date)->age,
            'state' => trim(last(explode(',', $row->dating_location))),
            'intention' => ['slug' => $row->slug, 'name' => $row->name],
        ];
    }
}
