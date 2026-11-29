<?php

namespace App\Modules\Communities;

use App\Models\User;
use App\Modules\Communities\Rooms\RoomChanged;
use App\Modules\Notifications\NotificationInbox;
use Illuminate\Support\Facades\DB;

final class CommunityModeration
{
    public function __construct(private CommunityAccess $access, private ManageCommunity $communities, private NotificationInbox $notifications) {}

    public function decide(User $actor, int $community, int $request, bool $approve, string $reason): void
    {
        $this->communities->locked($actor, $community, function (object $locked) use ($actor, $community, $request, $approve, $reason): void {
            $this->moderator($actor, $community);
            $row = DB::table('community_memberships')->where('community_id', $community)->where('id', $request)
                ->where('status', 'pending')->where('role', 'member')->first();
            abort_if($row === null, 404);
            if ($approve) {
                CommunityAccess::requireActivity($locked);
                abort_unless(User::query()->lockForUpdate()->find($row->user_id)?->canAccessAdultFeatures()
                    && $this->access->available($row->user_id)->where('communities.id', $community)->exists(), 404);
            }
            $this->access->membership($community, $row->user_id)->update(['status' => $approve ? 'active' : 'rejected', 'updated_at' => now()]);
            $this->audit($community, $actor->id, $row->user_id, $approve ? 'membership_approved' : 'membership_rejected', $reason);
            if ($approve) {
                $this->notifications->record($row->user_id, 'community_approved', $community);
            }
        });
    }

    public function changeMember(User $actor, int $community, int $user, string $action, string $reason): void
    {
        $this->communities->locked($actor, $community, function (object $locked) use ($actor, $community, $user, $action, $reason): void {
            $role = $this->moderator($actor, $community);
            if ($action === 'promote') {
                CommunityAccess::requireActivity($locked);
            }
            $target = $this->access->role($community, $user);
            abort_if($user === $actor->id || $target === 'owner' || $target === null || ($role === 'moderator' && $target !== 'member'), 404);
            if ($action === 'remove') {
                $changes = ['status' => 'removed', 'role' => 'member'];
            } else {
                abort_unless($role === 'owner', 403);
                $changes = ['role' => $action === 'promote' ? 'moderator' : 'member'];
            }
            $this->access->membership($community, $user)->update([...$changes, 'updated_at' => now()]);
            $this->audit($community, $actor->id, $user, 'member_'.$action, $reason);
        });
    }

    public function removeContent(User $actor, int $community, int $post, ?int $comment, string $reason): void
    {
        $this->communities->locked($actor, $community, function () use ($actor, $community, $post, $comment, $reason): void {
            $role = $this->moderator($actor, $community);
            $parent = DB::table('posts')->where('community_id', $community)->where('id', $post)->whereNull('deleted_at');
            abort_unless($parent->exists(), 404);
            $target = $comment === null ? $parent : DB::table('post_comments')->where('post_id', $post)->where('id', $comment)->whereNull('deleted_at');
            $author = $target->value('author_id');
            abort_if($author === null, 404);
            $authorRole = $this->access->role($community, $author);
            abort_if($role === 'moderator' && in_array($authorRole, ['owner', 'moderator'], true), 403);
            $target->update(['deleted_at' => now(), 'updated_at' => now()]);
            $this->audit($community, $actor->id, $author, $comment === null ? 'post_removed' : 'comment_removed', $reason, $post, $comment);
        });
    }

    public function moderator(User $actor, int $community): string
    {
        $this->access->requireVisible($actor->id, $community, true);
        $role = $this->access->role($community, $actor->id);
        abort_unless(in_array($role, ['owner', 'moderator'], true), 403);

        return $role;
    }

    public function review(int $community, string $decision, string $reason): bool
    {
        return DB::transaction(function () use ($community, $decision, $reason): bool {
            $row = DB::table('communities')->where('id', $community)->lockForUpdate()->first();
            if ($row?->status === 'active' && in_array($decision, ['restrict_activity', 'restore_activity'], true)) {
                $restricted = $decision === 'restrict_activity';
                if ((bool) $row->activity_restricted === $restricted) {
                    return false;
                }
                DB::table('communities')->where('id', $community)->update(['activity_restricted' => $restricted, 'updated_at' => now()]);
                $this->audit($community, null, $row->owner_id, 'community_'.$decision, $reason);

                return true;
            }
            $next = match ([$row?->status, $decision]) {
                ['pending', 'approve'], ['suspended', 'restore'] => 'active',
                ['pending', 'reject'] => 'rejected',
                ['active', 'suspend'] => 'suspended',
                default => null,
            };
            if ($next === null) {
                return false;
            }
            DB::table('communities')->where('id', $community)->update(['status' => $next, 'updated_at' => now()]);
            if ($next === 'active' && ! DB::table('community_rooms')->where('community_id', $community)->where('slug', 'general')->exists()) {
                DB::table('community_rooms')->insert([
                    'community_id' => $community, 'slug' => 'general', 'name' => 'General', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit($community, null, $row->owner_id, 'community_'.$decision, $reason);

            return true;
        }, attempts: 3);
    }

    public function removeRoomMessage(User $actor, int $community, int $room, int $message, string $reason): void
    {
        $this->communities->locked($actor, $community, function () use ($actor, $community, $room, $message, $reason): void {
            $role = $this->moderator($actor, $community);
            abort_unless(DB::table('community_rooms')->where('id', $room)->where('community_id', $community)->where('status', 'active')->exists(), 404);
            $query = DB::table('room_messages')->where('room_id', $room)->where('id', $message)->whereNull('deleted_at');
            $author = $query->value('author_id');
            abort_if($author === null, 404);
            abort_if($role === 'moderator' && in_array($this->access->role($community, $author), ['owner', 'moderator'], true), 403);
            $query->update(['deleted_at' => now(), 'updated_at' => now()]);
            $this->audit($community, $actor->id, $author, 'room_message_removed', $reason, roomMessage: $message);
            event(new RoomChanged($room));
        });
    }

    private function audit(int $community, ?int $actor, int $target, string $action, string $reason, ?int $post = null, ?int $comment = null, ?int $roomMessage = null): void
    {
        DB::table('community_moderation_actions')->insert([
            'community_id' => $community, 'actor_id' => $actor, 'target_user_id' => $target,
            'action' => $action, 'reason' => $reason, 'post_id' => $post, 'comment_id' => $comment,
            'room_message_id' => $roomMessage, 'created_at' => now(),
        ]);
    }
}
