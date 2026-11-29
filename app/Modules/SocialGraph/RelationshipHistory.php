<?php

namespace App\Modules\SocialGraph;

use App\Http\Responses\ApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RelationshipHistory
{
    public function record(int $actor, int $peer, string $event): void
    {
        DB::table('relationship_events')->insert([
            'actor_id' => $actor, 'peer_id' => $peer, 'event' => $event, 'created_at' => now(),
        ]);
    }

    public function enforceRequestCooldown(int $requester, int $recipient): void
    {
        $retryAt = max(
            $this->expiresAt($recipient, $requester, 'connection_rejected', 'rejection'),
            $this->expiresAt($requester, $recipient, 'connection_cancelled', 'cancellation'),
        );
        $seconds = $retryAt - now()->timestamp;
        if ($seconds > 0) {
            throw new ApiException(429, 'connection_request_cooldown', 'Try again later.', ['Retry-After' => (string) $seconds]);
        }
    }

    private function expiresAt(int $actor, int $peer, string $event, string $setting): int
    {
        $last = DB::table('relationship_events')->where([
            'actor_id' => $actor, 'peer_id' => $peer, 'event' => $event,
        ])->max('created_at');

        return $last ? Carbon::parse($last)->timestamp + config('social_graph.'.$setting.'_cooldown_seconds') : 0;
    }
}
