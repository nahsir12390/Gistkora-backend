<?php

namespace App\Modules\Dating\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class MutualDatingMatchCreated implements ShouldDispatchAfterCommit
{
    public function __construct(public int $matchId, public int $lowerUserId, public int $higherUserId) {}
}
