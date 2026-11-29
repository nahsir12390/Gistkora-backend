<?php

namespace App\Modules\Dating;

use App\Modules\Dating\Events\DatingMatchTerminated;
use Illuminate\Database\Eloquent\Builder;

final class DatingMatchLifecycle
{
    // Called while the enclosing transaction holds both account locks.
    public function terminate(int $actor, int $peer, string $reason): void
    {
        $match = DatingMatch::between($actor, $peer)->where('status', 'active')->first();
        if ($match) {
            $match->update(['status' => 'terminated', 'unmatched_at' => now(), 'end_reason' => $reason]);
            event(new DatingMatchTerminated($match->id, $actor, $reason));
        }

        DatingInteraction::query()->where('active_slot', 1)
            ->where(fn (Builder $pair) => $pair
                ->where(fn (Builder $edge) => $edge->where('actor_id', $actor)->where('target_id', $peer))
                ->orWhere(fn (Builder $edge) => $edge->where('actor_id', $peer)->where('target_id', $actor)))
            ->update(['ended_at' => now(), 'end_reason' => $reason]);
    }
}
