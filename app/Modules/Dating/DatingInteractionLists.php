<?php

namespace App\Modules\Dating;

use App\Models\User;
use App\Modules\SocialGraph\SocialGraph;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DatingInteractionLists
{
    public function __construct(private DatingAccess $access, private DiscoveryCursor $cursor, private SocialGraph $graph) {}

    public function page(int $viewer, bool $matches, int $size, ?string $encoded): array
    {
        abort_unless($this->access->eligibleProfiles()->where('dating_profiles.user_id', $viewer)->exists(), 403);
        $requester = $this->access->eligibleProfiles()->where('dating_profiles.user_id', $viewer)->selectRaw('1');
        $query = $this->access->eligibleCandidates($viewer)->whereExists($requester);
        $purpose = $matches ? 'matches' : 'likes';
        $key = $matches ? 'owner_matches.id' : 'dating_interactions.id';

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

        if ($encoded !== null) {
            $query->where($key, '<', $this->cursor->decode($viewer, $encoded, $purpose)['id']);
        }

        $rows = $query->orderByDesc($key)->limit($size + 1)
            ->get(["$key as edge_id", 'dating_profiles.id as candidate_id', 'dating_profiles.dating_display_name', 'users.dating_birth_date', 'users.dating_location', 'dating_profiles.user_id as peer_id']);
        $items = $rows->take($size);

        return [
            'items' => $items->map(fn (object $item): array => $matches
                ? ['id' => $item->edge_id, ...$this->card($item), 'peer_user_id' => $item->peer_id, 'relationship' => $this->graph->status(User::findOrFail($viewer), User::findOrFail($item->peer_id), datingMatchContext: true)]
                : $this->card($item))->all(),
            'next_cursor' => $rows->count() > $size
                ? $this->cursor->encode($viewer, 0, $items->last()->edge_id, $purpose)
                : null,
        ];
    }
    private function card(object $item): array
    {
        return [
            'candidate_id' => $item->candidate_id,
            'display_name' => $item->dating_display_name,
            'age' => \Illuminate\Support\Carbon::parse($item->dating_birth_date)->age,
            'state' => trim(last(explode(',', $item->dating_location))),
        ];
    }
}
