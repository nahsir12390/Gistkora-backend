<?php

namespace App\Modules\Dating;

use App\Models\User;
use App\Modules\SocialGraph\SocialGraph;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DatingInteractionLists
{
    public function __construct(private DatingAccess $access, private DiscoveryCursor $cursor, private SocialGraph $graph) {}

    public function page(int $viewer, bool $matches, int $size, ?string $encoded): array
    {
        abort_unless($this->access->eligibleProfiles()->where('dating_profiles.user_id', $viewer)->exists(), 403);
        $query = $this->activity($viewer, $matches);
        $purpose = $matches ? 'matches' : 'likes';
        $key = $matches ? 'owner_matches.id' : 'dating_interactions.id';
        if ($encoded !== null) {
            $query->where($key, '<', $this->cursor->decode($viewer, $encoded, $purpose)['id']);
        }

        $rows = $query->leftJoin('dating_photos', 'dating_photos.dating_profile_id', '=', 'dating_profiles.id')
            ->orderByDesc($key)->limit($size + 1)
            ->get(["$key as edge_id", 'dating_profiles.id as candidate_id', 'dating_profiles.dating_display_name',
                'users.dating_birth_date', 'users.dating_location', 'dating_profiles.user_id as peer_id',
                'dating_photos.dating_profile_id as photo_id']);
        $items = $rows->take($size);

        return [
            'items' => $items->map(fn (object $item): array => $matches
                ? ['id' => $item->edge_id, ...$this->card($item, $purpose), 'peer_user_id' => $item->peer_id, 'relationship' => $this->graph->status(User::findOrFail($viewer), User::findOrFail($item->peer_id), datingMatchContext: true)]
                : $this->card($item, $purpose))->all(),
            'next_cursor' => $rows->count() > $size
                ? $this->cursor->encode($viewer, 0, $items->last()->edge_id, $purpose)
                : null,
        ];
    }

    public function photo(int $viewer, bool $matches, string $candidate): ?string
    {
        return $this->activity($viewer, $matches)
            ->join('dating_photos', 'dating_photos.dating_profile_id', '=', 'dating_profiles.id')
            ->where('dating_profiles.id', $candidate)->value('dating_photos.encoded_photo');
    }

    private function activity(int $viewer, bool $matches): Builder
    {
        $requester = $this->access->eligibleProfiles()->where('dating_profiles.user_id', $viewer)->selectRaw('1');
        $query = $this->access->eligibleCandidates($viewer)->whereExists($requester);
        if ($matches) {
            $lower = DB::table('dating_matches')->where('lower_user_id', $viewer)->where('status', 'active')
                ->select('id', 'higher_user_id as peer_id');
            $higher = DB::table('dating_matches')->where('higher_user_id', $viewer)->where('status', 'active')
                ->select('id', 'lower_user_id as peer_id');
            $query->joinSub($lower->unionAll($higher), 'owner_matches', 'owner_matches.peer_id', '=', 'dating_profiles.user_id');
        } else {
            $query->join('dating_interactions', 'dating_interactions.target_id', '=', 'dating_profiles.user_id')
                ->where('dating_interactions.actor_id', $viewer)->where('dating_interactions.active_slot', 1)
                ->where('dating_interactions.type', 'like')
                ->whereNotExists(fn (Builder $match) => $match->selectRaw('1')->from('dating_matches')
                    ->whereRaw('lower_user_id = LEAST(?, dating_profiles.user_id)', [$viewer])
                    ->whereRaw('higher_user_id = GREATEST(?, dating_profiles.user_id)', [$viewer]));
        }

        return $query;
    }

    public function manage(int $viewer, int $size, ?string $encoded): array
    {
        $query = DB::table('dating_matches')->where('status', 'active')
            ->where(fn (Builder $pair) => $pair->where('lower_user_id', $viewer)->orWhere('higher_user_id', $viewer));
        if ($encoded !== null) {
            $query->where('id', '<', $this->cursor->decode($viewer, $encoded, 'manage-matches')['id']);
        }
        $rows = $query->orderByDesc('id')->limit($size + 1)->get(['id', 'matched_at']);
        $items = $rows->take($size);

        return [
            'items' => $items->all(),
            'next_cursor' => $rows->count() > $size
                ? $this->cursor->encode($viewer, 0, $items->last()->id, 'manage-matches')
                : null,
        ];
    }

    private function card(object $item, string $purpose): array
    {
        return [
            'candidate_id' => $item->candidate_id,
            'photo_path' => $item->photo_id === null ? null : '/api/v1/me/dating/'.$purpose.'/'.$item->candidate_id.'/photo',
            'display_name' => $item->dating_display_name,
            'age' => Carbon::parse($item->dating_birth_date)->age,
            'state' => trim(last(explode(',', $item->dating_location))),
        ];
    }
}
