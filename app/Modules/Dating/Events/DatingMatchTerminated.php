<?php

namespace App\Modules\Dating\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DatingMatchTerminated implements ShouldDispatchAfterCommit
{
    public function __construct(public int $matchId, public int $actorId, public string $reason) {}
}
