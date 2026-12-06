<?php

namespace App\Modules\SocialGraph;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Dating\DatingMatchLifecycle;
use App\Modules\Identity\AccountPair;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Messaging\NotifyConversationAccess;
use App\Modules\Notifications\NotificationInbox;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SocialGraph
{
    public function __construct(
        private RelationshipHistory $history,
        private AccountPair $accounts,
        private DatingMatchLifecycle $datingMatches,
        private NotifyConversationAccess $conversationAccess,
        private NotificationInbox $notifications,
    ) {}

    public function follow(User $actor, int $peerId): void
    {
        $this->withPair($actor, $peerId, function (User $lockedActor, User $peer): void {
            $this->requireAvailable($lockedActor, $peer);
            abort_unless($this->hasPublicProfile($peer) && $peer->profile->allow_follows, 404);
            $this->addEdge('follows', ['follower_id' => $lockedActor->id, 'followed_id' => $peer->id]);
        });
    }

    public function unfollow(User $actor, int $peerId): void
    {
        $this->withPair($actor, $peerId, fn (User $lockedActor, User $peer) => $this->followEdge($lockedActor->id, $peer->id)->delete());
    }

    public function requestConnection(User $actor, int $peerId, ?string $introduction = null): string
    {
        return $this->withPair($actor, $peerId, function (User $lockedActor, User $peer) use ($introduction): string {
            $this->requireAvailable($lockedActor, $peer);
            $connection = Connection::between($lockedActor->id, $peer->id)->first();

            if ($connection?->status === 'accepted') {
                return 'connected';
            }

            if ($connection && $connection->requester_id !== $lockedActor->id) {
                throw new ApiException(409, 'incoming_connection_request', 'Respond to the existing incoming request.');
            }

            if (! $connection) {
                abort_unless($peer->profile?->allow_connection_requests, 404);
                $this->history->enforceRequestCooldown($lockedActor->id, $peer->id);
                $connection = Connection::query()->create([
                    'lower_user_id' => min($lockedActor->id, $peer->id),
                    'higher_user_id' => max($lockedActor->id, $peer->id),
                    'requester_id' => $lockedActor->id,
                    'introduction' => $introduction,
                ]);
                $this->history->record($lockedActor->id, $peer->id, 'connection_requested');
                $this->notifications->record($peer->id, 'connection_request', $connection->id);
            }

            return 'outgoing_pending';
        });
    }

    public function reportIntroduction(User $actor, int $peerId, int $connectionId, string $reason): void
    {
        $this->withPair($actor, $peerId, function (User $recipient, User $sender) use ($connectionId, $reason): void {
            $this->requireAvailable($recipient, $sender);
            $connection = Connection::between($recipient->id, $sender->id)
                ->whereKey($connectionId)->where('requester_id', $sender->id)
                ->where('status', 'pending')->whereNotNull('introduction')->firstOrFail();

            DB::table('connection_introduction_reports')->upsert([[
                'connection_id' => $connection->id,
                'reporter_id' => $recipient->id,
                'target_id' => $sender->id,
                'reason' => $reason,
                'evidence' => Crypt::encryptString($connection->introduction),
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['connection_id'], ['connection_id']);
        });
    }

    public function respondToConnection(User $actor, int $peerId, string $action): void
    {
        abort_unless(in_array($action, ['accept', 'reject', 'cancel', 'remove'], true), 404);

        $this->withPair($actor, $peerId, function (User $lockedActor, User $peer) use ($action): void {
            abort_if(UserBlock::between($lockedActor->id, $peer->id), 404);
            $connection = Connection::between($lockedActor->id, $peer->id)->firstOrFail();
            $sender = $connection->requester_id === $lockedActor->id;

            if ($action === 'remove') {
                abort_unless($connection->status === 'accepted', 404);
                $connection->delete();
                $this->history->record($lockedActor->id, $peer->id, 'connection_removed');
                $this->conversationAccess->changed($lockedActor->id, $peer->id);

                return;
            }

            abort_unless($sender === ($action === 'cancel'), 404);

            if ($action === 'accept') {
                $this->requireAvailable($lockedActor, $peer);
                if ($connection->status === 'pending') {
                    $connection->update(['status' => 'accepted', 'introduction' => null]);
                    $this->history->record($lockedActor->id, $peer->id, 'connection_accepted');
                    $this->notifications->record($peer->id, 'connection_accepted', $connection->id);
                    $this->conversationAccess->changed($lockedActor->id, $peer->id);
                }

                return;
            }

            abort_unless($connection->status === 'pending', 404);
            $connection->delete();
            $this->history->record($lockedActor->id, $peer->id, $action === 'reject' ? 'connection_rejected' : 'connection_cancelled');
        });
    }

    public function block(User $actor, int $peerId): void
    {
        $this->withPair($actor, $peerId, function (User $lockedActor, User $peer): void {
            $pair = ['blocker_id' => $lockedActor->id, 'blocked_id' => $peer->id];
            if (! DB::table('user_blocks')->where($pair)->exists()) {
                DB::table('user_blocks')->insert([...$pair, 'created_at' => now()]);
                $this->history->record($lockedActor->id, $peer->id, 'user_blocked');
            }
            $this->followEdge($lockedActor->id, $peer->id)->delete();
            $this->followEdge($peer->id, $lockedActor->id)->delete();
            if (Connection::between($lockedActor->id, $peer->id)->delete()) {
                $this->history->record($lockedActor->id, $peer->id, 'connection_removed_by_block');
            }
            $this->datingMatches->terminate($lockedActor->id, $peer->id, 'blocked');
            $this->conversationAccess->changed($lockedActor->id, $peer->id);
        });
    }

    public function unblock(User $actor, int $peerId): void
    {
        $this->withPair($actor, $peerId, function (User $lockedActor, User $peer): void {
            if (DB::table('user_blocks')->where('blocker_id', $lockedActor->id)->where('blocked_id', $peer->id)->delete()) {
                $this->history->record($lockedActor->id, $peer->id, 'user_unblocked');
            }
        });
    }

    public function blocks(int $viewer): Builder
    {
        return DB::table('user_blocks')->where('blocker_id', $viewer)->select('blocked_id')->orderBy('blocked_id');
    }

    public function status(User $actor, User $peer, bool $datingMatchContext = false): array
    {
        $this->requireAvailable($actor, $peer);
        $following = $this->followEdge($actor->id, $peer->id)->exists();
        $followedBy = $this->followEdge($peer->id, $actor->id)->exists();
        $connection = Connection::between($actor->id, $peer->id)->first();
        abort_unless($datingMatchContext || $following || $followedBy || $connection || $this->hasPublicProfile($peer), 404);

        return [
            'following' => $following,
            'followed_by' => $followedBy,
            'can_follow' => $this->hasPublicProfile($peer) && (bool) $peer->profile->allow_follows,
            'can_request_connection' => (bool) $peer->profile?->allow_connection_requests,
            'connection' => match (true) {
                $connection === null => 'none',
                $connection->status === 'accepted' => 'connected',
                $connection->requester_id === $actor->id => 'outgoing_pending',
                default => 'incoming_pending',
            },
        ];
    }

    public function follows(int $viewer, bool $followers): Builder
    {
        $ownerColumn = $followers ? 'followed_id' : 'follower_id';
        $peerColumn = $followers ? 'follower_id' : 'followed_id';
        $query = DB::table('follows')->where($ownerColumn, $viewer)
            ->select($peerColumn.' as user_id');

        return $this->visiblePeers($query, $viewer, 'follows.'.$peerColumn)->orderBy('user_id');
    }

    public function connections(int $viewer, string $status): Builder
    {
        $lower = DB::table('connections')->where('lower_user_id', $viewer)->where('status', $status)
            ->select('id as connection_id', 'higher_user_id as user_id', 'requester_id', 'introduction');
        $higher = DB::table('connections')->where('higher_user_id', $viewer)->where('status', $status)
            ->select('id as connection_id', 'lower_user_id as user_id', 'requester_id', 'introduction');
        $query = DB::query()->fromSub($lower->unionAll($higher), 'edges')->select('edges.*');

        return $this->visiblePeers($query, $viewer, 'edges.user_id')->orderByDesc('connection_id');
    }

    private function visiblePeers(Builder $query, int $viewer, string $peerColumn): Builder
    {
        EligibilityPolicy::filterAdultAccounts($query->join('users as peer', 'peer.id', '=', $peerColumn), 'peer');

        return UserBlock::excludePeers($query, $viewer, $peerColumn);
    }

    private function withPair(User $actor, int $peerId, Closure $operation): mixed
    {
        return $this->accounts->run($actor, $peerId, $operation);
    }

    private function requireAvailable(User $actor, User $peer): void
    {
        abort_unless($actor->canAccessAdultFeatures(), 403);
        abort_unless($peer->canAccessAdultFeatures() && ! UserBlock::between($actor->id, $peer->id), 404);
    }

    private function hasPublicProfile(User $user): bool
    {
        $profile = $user->profile;

        return $profile && $profile->visibility === 'public' && $profile->missingRequiredFields() === [];
    }

    private function followEdge(int $follower, int $followed): Builder
    {
        return DB::table('follows')->where('follower_id', $follower)->where('followed_id', $followed);
    }

    private function addEdge(string $table, array $pair): void
    {
        DB::table($table)->upsert([['created_at' => now(), ...$pair]], array_keys($pair), [array_key_first($pair)]);
    }
}
