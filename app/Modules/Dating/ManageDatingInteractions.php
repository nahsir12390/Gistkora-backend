<?php

namespace App\Modules\Dating;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Dating\Events\DatingInterestRecorded;
use App\Modules\Dating\Events\MutualDatingMatchCreated;
use App\Modules\Identity\AccountPair;
use App\Modules\Notifications\NotificationInbox;
use Closure;

final class ManageDatingInteractions
{
    public function __construct(
        private AccountPair $accounts,
        private DatingDiscovery $discovery,
        private DatingAccess $access,
        private DatingMatchLifecycle $matches,
        private NotificationInbox $notifications,
    ) {}

    public function like(User $actor, int $candidate): array
    {
        return $this->withCandidate($actor, $candidate, function (User $owner, User $peer): array {
            $match = $this->currentMatch($owner, $peer);
            if ($match) {
                return ['status' => 'matched', 'match_id' => $match->id];
            }

            $outgoing = DatingInteraction::activeFrom($owner->id, $peer->id)->first();
            abort_if($outgoing?->type === 'pass' && $outgoing->suppressed_until->isFuture(), 404);
            if ($outgoing?->type !== 'like') {
                if ($outgoing) {
                    $outgoing->update(['ended_at' => now(), 'end_reason' => 'replaced']);
                }
                $outgoing = DatingInteraction::query()->create(['actor_id' => $owner->id, 'target_id' => $peer->id, 'type' => 'like']);
                event(new DatingInterestRecorded($outgoing->id, $owner->id, $peer->id));
            }

            if (! DatingInteraction::activeFrom($peer->id, $owner->id)->where('type', 'like')->exists()) {
                return ['status' => 'liked', 'match_id' => null];
            }

            $match = DatingMatch::query()->create([
                'lower_user_id' => min($owner->id, $peer->id),
                'higher_user_id' => max($owner->id, $peer->id),
                'matched_at' => now(),
            ]);
            event(new MutualDatingMatchCreated($match->id, $match->lower_user_id, $match->higher_user_id));
            $this->notifications->record($owner->id, 'dating_match', $match->id);
            $this->notifications->record($peer->id, 'dating_match', $match->id);

            return ['status' => 'matched', 'match_id' => $match->id];
        });
    }

    public function pass(User $actor, int $candidate): void
    {
        $this->withCandidate($actor, $candidate, function (User $owner, User $peer): void {
            $this->requireNoMatch($owner, $peer);
            $outgoing = DatingInteraction::activeFrom($owner->id, $peer->id)->first();
            if ($outgoing?->type === 'pass' && $outgoing->suppressed_until->isFuture()) {
                return;
            }
            if ($outgoing) {
                $outgoing->update(['ended_at' => now(), 'end_reason' => 'replaced']);
            }
            DatingInteraction::query()->create([
                'actor_id' => $owner->id, 'target_id' => $peer->id, 'type' => 'pass',
                'suppressed_until' => now()->addMinutes(config('dating.pass_suppression_minutes')),
            ]);
        });
    }

    public function withdraw(User $actor, int $candidate): void
    {
        $this->withCandidate($actor, $candidate, function (User $owner, User $peer): void {
            $this->requireNoMatch($owner, $peer);
            DatingInteraction::activeFrom($owner->id, $peer->id)->where('type', 'like')
                ->update(['ended_at' => now(), 'end_reason' => 'withdrawn']);
        });
    }

    public function unmatch(User $actor, int $matchId): void
    {
        $match = DatingMatch::query()->whereKey($matchId)
            ->where(fn ($query) => $query->where('lower_user_id', $actor->id)->orWhere('higher_user_id', $actor->id))->firstOrFail();
        $peer = $match->lower_user_id === $actor->id ? $match->higher_user_id : $match->lower_user_id;

        $this->accounts->run($actor, $peer, function (User $owner, User $target) use ($matchId): void {
            // Ending consent must not depend on the peer's current dating eligibility.
            $active = DatingMatch::between($owner->id, $target->id)
                ->whereKey($matchId)->where('status', 'active')->exists();
            if (! $active) {
                return;
            }
            $this->matches->terminate($owner->id, $target->id, 'unmatched');
        });
    }

    private function withCandidate(User $actor, int $candidate, Closure $operation): mixed
    {
        abort_unless($actor->canAccessAdultFeatures(), 403);
        $peerId = DatingProfile::query()->whereKey($candidate)->value('user_id');
        abort_if($peerId === null, 404);

        return $this->accounts->run($actor, $peerId, function (User $owner, User $peer) use ($candidate, $operation): mixed {
            abort_unless($this->discovery->compatibleCandidates($owner->id)
                ->where('dating_profiles.id', $candidate)->where('dating_profiles.user_id', $peer->id)->exists(), 404);

            return $operation($owner, $peer);
        }, 'candidate_id');
    }

    private function assertPeer(User $owner, User $peer): void
    {
        abort_unless($this->access->eligibleProfiles()->where('dating_profiles.user_id', $owner->id)->exists(), 403);
        abort_unless($this->access->eligibleCandidates($owner->id)->where('dating_profiles.user_id', $peer->id)->exists(), 404);
    }

    private function currentMatch(User $owner, User $peer): ?DatingMatch
    {
        $match = DatingMatch::between($owner->id, $peer->id)->first();
        abort_if($match?->status === 'terminated', 404);

        return $match;
    }

    private function requireNoMatch(User $owner, User $peer): void
    {
        if ($this->currentMatch($owner, $peer)) {
            throw new ApiException(409, 'dating_match_active', 'End the current match before changing this interaction.');
        }
    }
}
