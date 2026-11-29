<?php

namespace App\Modules\SocialGraph;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class UserBlock
{
    public static function between(int $first, int $second): bool
    {
        return DB::table('user_blocks')
            ->where(fn (Builder $query) => $query->where('blocker_id', $first)->where('blocked_id', $second))
            ->orWhere(fn (Builder $query) => $query->where('blocker_id', $second)->where('blocked_id', $first))
            ->exists();
    }

    public static function excludePeers(Builder $query, int $viewer, string $peerColumn): Builder
    {
        return $query
            ->whereNotExists(fn (Builder $block) => $block->selectRaw('1')->from('user_blocks')
                ->where('blocker_id', $viewer)->whereColumn('blocked_id', $peerColumn))
            ->whereNotExists(fn (Builder $block) => $block->selectRaw('1')->from('user_blocks')
                ->where('blocked_id', $viewer)->whereColumn('blocker_id', $peerColumn));
    }
}
