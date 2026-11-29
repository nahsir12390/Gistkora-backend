<?php

namespace App\Modules\Dating\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DatingInterestRecorded implements ShouldDispatchAfterCommit
{
    public function __construct(public int $interactionId, public int $actorId, public int $targetId) {}
}
