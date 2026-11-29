<?php

namespace App\Modules\Messaging;

use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\SocialGraph\Connection;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ConversationAccess
{
    public function between(int $first, int $second): Builder
    {
        return DB::table('private_conversations')->where('lower_user_id', min($first, $second))
            ->where('higher_user_id', max($first, $second));
    }

    public function owned(int $viewer): Builder
    {
        return DB::table('private_conversations as conversations')->join('private_conversation_participants as own', fn ($join) => $join
            ->on('own.conversation_id', '=', 'conversations.id')->where('own.user_id', $viewer))
            ->where(fn (Builder $pair) => $pair->where('conversations.lower_user_id', $viewer)->orWhere('conversations.higher_user_id', $viewer));
    }

    public function visible(int $viewer): Builder
    {
        $query = $this->owned($viewer)
            ->join('users as peer', 'peer.id', '=', DB::raw(
                'CASE WHEN conversations.lower_user_id = own.user_id THEN conversations.higher_user_id ELSE conversations.lower_user_id END',
            ))
            ->join('users as viewer', 'viewer.id', '=', 'own.user_id')
            ->join('connections', fn ($join) => $join->on('connections.lower_user_id', '=', 'conversations.lower_user_id')
                ->on('connections.higher_user_id', '=', 'conversations.higher_user_id')->where('connections.status', 'accepted'));
        EligibilityPolicy::filterAdultAccounts($query, 'viewer');
        EligibilityPolicy::filterAdultAccounts($query, 'peer');

        return UserBlock::excludePeers($query, $viewer, 'peer.id');
    }

    public function requirePair(User $actor, User $peer): void
    {
        abort_unless($actor->canAccessAdultFeatures(), 403);
        abort_unless($peer->canAccessAdultFeatures()
            && ! UserBlock::between($actor->id, $peer->id)
            && Connection::between($actor->id, $peer->id)->where('status', 'accepted')->exists(), 404);
    }
}
