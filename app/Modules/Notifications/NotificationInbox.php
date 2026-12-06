<?php

namespace App\Modules\Notifications;

use App\Models\User;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Dating\DatingAccess;
use App\Modules\Feed\FeedAccess;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Messaging\ConversationAccess;
use App\Modules\Messaging\ConversationChanged;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class NotificationInbox
{
    public function __construct(
        private ConversationAccess $conversations,
        private CommunityAccess $communities,
        private DatingAccess $dating,
        private FeedAccess $feed,
        private NotificationPreferences $preferences,
    ) {}

    public function record(int $recipient, string $category, int $subject): void
    {
        if (! config('communications.notifications_enabled')) {
            return;
        }
        $created = DB::table('in_app_notifications')->insertOrIgnore([
            'user_id' => $recipient, 'category' => $category, 'subject_id' => $subject, 'created_at' => now(),
        ]);
        if (! $created) {
            return;
        }
        $id = $this->visible($recipient)->where('notice.category', $category)->where('notice.subject_id', $subject)->value('notice.id');
        if ($id === null) {
            DB::table('in_app_notifications')->where(['user_id' => $recipient, 'category' => $category, 'subject_id' => $subject])->delete();

            return;
        }
        if (config('messaging.realtime') && config('messaging.enabled')) {
            event(new ConversationChanged([$recipient], 'notification_created'));
        }
        if (config('communications.push_enabled') && $this->preferences->get($recipient)['push']) {
            DB::afterCommit(static function () use ($id, $recipient): void {
                try {
                    Bus::dispatch(new DeliverPush($id, $recipient));
                    Log::info('Push notice queued.');
                } catch (\Throwable $error) {
                    Log::warning('Push notice queueing failed.', ['exception' => $error::class]);
                }
            });
        }
    }

    public function readConversationThrough(int $recipient, int $conversation, int $sender, int $message): int
    {
        if (! config('communications.notifications_enabled')) {
            return 0;
        }

        $messages = DB::table('private_messages')->where('conversation_id', $conversation)
            ->where('sender_id', $sender)->where('id', '<=', $message)->select('id');
        $categories = config('communications.voice_enabled') ? ['private_message', 'voice_note'] : ['private_message'];

        return DB::table('in_app_notifications')->where('user_id', $recipient)->whereIn('category', $categories)
            ->whereIn('subject_id', $messages)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function visible(int $viewer): Builder
    {
        $query = DB::table('in_app_notifications as notice')->where('notice.user_id', $viewer);
        if (! config('communications.notifications_enabled') || ! User::query()->find($viewer)?->canAccessAdultFeatures()) {
            return $query->whereRaw('1 = 0');
        }
        $preferences = $this->preferences->get($viewer);

        return $query->where(function (Builder $types) use ($viewer, $preferences): void {
            $types->whereRaw('1 = 0');
            if ($preferences['messages'] && config('messaging.enabled')) {
                $messages = DB::table('private_messages as message')->whereColumn('message.id', 'notice.subject_id')
                    ->whereNull('message.deleted_at')->where('message.sender_id', '<>', $viewer)
                    ->whereExists($this->conversations->visible($viewer)->where('own.muted', false)
                        ->whereRaw('message.id > COALESCE(own.cleared_through_message_id, 0)')
                        ->whereColumn('conversations.id', 'message.conversation_id')->selectRaw('1'))->selectRaw('1');
                $categories = config('communications.voice_enabled') ? ['private_message', 'voice_note'] : ['private_message'];
                $types->orWhere(fn (Builder $branch) => $branch->whereIn('notice.category', $categories)->whereExists($messages));
            }
            if ($preferences['connections']) {
                $connections = DB::table('connections as edge')
                    ->join('users as peer', 'peer.id', '=', DB::raw('CASE WHEN edge.lower_user_id = '.(int) $viewer.' THEN edge.higher_user_id ELSE edge.lower_user_id END'))
                    ->whereColumn('edge.id', 'notice.subject_id')->where(fn (Builder $pair) => $pair
                    ->where('edge.lower_user_id', $viewer)->orWhere('edge.higher_user_id', $viewer))
                    ->where(fn (Builder $state) => $state
                        ->where(fn (Builder $pending) => $pending->where('notice.category', 'connection_request')->where('edge.status', 'pending')->where('edge.requester_id', '<>', $viewer))
                        ->orWhere(fn (Builder $accepted) => $accepted->where('notice.category', 'connection_accepted')->where('edge.status', 'accepted')->where('edge.requester_id', $viewer)))
                    ->selectRaw('1');
                UserBlock::excludePeers(EligibilityPolicy::filterAdultAccounts($connections, 'peer'), $viewer, 'peer.id');
                $types->orWhere(fn (Builder $branch) => $branch->whereIn('notice.category', ['connection_request', 'connection_accepted'])->whereExists($connections));
            }
            if ($preferences['feed']) {
                $posts = $this->feed->posts($viewer)->whereColumn('posts.id', 'notice.subject_id')
                    ->where('posts.author_id', '<>', $viewer)->whereIn('posts.visibility', ['public', 'connections'])
                    ->where(fn (Builder $audience) => $audience
                        ->whereExists(fn (Builder $connection) => $connection->from('connections')->selectRaw('1')
                            ->where('status', 'accepted')->whereRaw('lower_user_id = LEAST(?, posts.author_id)', [$viewer])
                            ->whereRaw('higher_user_id = GREATEST(?, posts.author_id)', [$viewer]))
                        ->orWhere(fn (Builder $follower) => $follower->where('posts.visibility', 'public')
                            ->whereExists(fn (Builder $follow) => $follow->from('follows')->selectRaw('1')
                                ->where('follower_id', $viewer)->whereColumn('followed_id', 'posts.author_id'))))
                    ->selectRaw('1');
                $types->orWhere(fn (Builder $branch) => $branch->where('notice.category', 'post_published')->whereExists($posts));
            }
            if ($preferences['communities']) {
                $types->orWhere(fn (Builder $branch) => $branch->where('notice.category', 'community_approved')
                    ->whereExists($this->communities->visible($viewer, true)->whereColumn('communities.id', 'notice.subject_id')->selectRaw('1')));
            }
            foreach (['post_comment' => $preferences['feed'], 'community_comment' => $preferences['communities']] as $category => $enabled) {
                if (! $enabled) {
                    continue;
                }
                $comments = $this->feed->comments($viewer)->join('posts', 'posts.id', '=', 'post_comments.post_id')
                    ->whereColumn('post_comments.id', 'notice.subject_id')->whereNull('posts.deleted_at')
                    ->where('posts.author_id', $viewer)->where('post_comments.author_id', '<>', $viewer)->selectRaw('1');
                if ($category === 'community_comment') {
                    $comments->whereExists($this->communities->visible($viewer, true)
                        ->whereColumn('communities.id', 'posts.community_id')->selectRaw('1'));
                } else {
                    $comments->whereNull('posts.community_id');
                }
                $types->orWhere(fn (Builder $branch) => $branch->where('notice.category', $category)->whereExists($comments));
            }
            if ($preferences['dating'] && config('dating.matching_enabled')) {
                $types->orWhere(fn (Builder $branch) => $branch->where('notice.category', 'dating_match')
                    ->whereExists($this->dating->eligibleProfiles()->where('dating_profiles.user_id', $viewer)->selectRaw('1'))
                    ->whereExists($this->dating->eligibleCandidates($viewer)
                        ->join('dating_matches as match_edge', function ($join) use ($viewer): void {
                            $join->whereRaw('match_edge.lower_user_id = LEAST(?, dating_profiles.user_id)', [$viewer])
                                ->whereRaw('match_edge.higher_user_id = GREATEST(?, dating_profiles.user_id)', [$viewer]);
                        })->where('match_edge.status', 'active')->whereColumn('match_edge.id', 'notice.subject_id')->selectRaw('1')));
            }
        });
    }

    public function activity(int $viewer, string $filter): Builder
    {
        $visible = $this->items($viewer)
            ->selectSub(DB::table('private_messages as activity_message')
                ->whereColumn('activity_message.id', 'notice.subject_id')->select('activity'), 'message_activity')
            ->selectSub(DB::table('private_messages as sender_message')
                ->join('user_profiles as sender_profile', 'sender_profile.user_id', '=', 'sender_message.sender_id')
                ->whereColumn('sender_message.id', 'notice.subject_id')->select('sender_profile.display_name'), 'message_sender')
            ->selectSub(DB::table('connections as activity_connection')
                ->join('user_profiles as connection_profile', 'connection_profile.user_id', '=', DB::raw(
                    'CASE WHEN activity_connection.lower_user_id = '.(int) $viewer.' THEN activity_connection.higher_user_id ELSE activity_connection.lower_user_id END',
                ))->whereColumn('activity_connection.id', 'notice.subject_id')->where('connection_profile.visibility', 'public')->select('connection_profile.display_name'), 'connection_sender');

        $rows = DB::query()->fromSub($visible, 'visible_notice');
        match ($filter) {
            'connections' => $rows->whereIn('category', ['connection_request', 'connection_accepted']),
            'dating' => $rows->where('category', 'dating_match'),
            'games' => $rows->where('category', 'private_message')->where('message_activity', 'game'),
            default => null,
        };
        $grouped = "category IN ('private_message', 'voice_note') AND conversation_id IS NOT NULL AND COALESCE(message_activity, '') <> 'game'";
        $partition = "PARTITION BY CASE WHEN $grouped THEN conversation_id END, CASE WHEN $grouped THEN NULL ELSE id END";
        $rows->select('visible_notice.*')
            ->selectRaw("COUNT(*) OVER ($partition) AS activity_count")
            ->selectRaw("SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) OVER ($partition) AS unread_count")
            ->selectRaw("ROW_NUMBER() OVER ($partition ORDER BY id DESC) AS activity_rank");

        return DB::query()->fromSub($rows, 'activity')->where('activity_rank', 1);
    }

    public function presentActivity(object $row): array
    {
        $item = $this->present($row);
        $message = in_array($row->category, ['private_message', 'voice_note'], true);
        $sender = match (true) {
            $message => $row->message_sender,
            in_array($row->category, ['connection_request', 'connection_accepted'], true) => $row->connection_sender,
            default => null,
        };

        return [
            ...$item,
            'activity_kind' => $message && $row->message_activity === 'game' ? 'game_invitation' : $row->category,
            'actor_name' => $sender,
            'activity_count' => (int) $row->activity_count,
            'unread_count' => (int) $row->unread_count,
        ];
    }

    public function present(object $row): array
    {
        $path = match ($row->category) {
            'private_message', 'voice_note' => '/api/v1/conversations/'.$row->conversation_id.'/messages',
            'community_approved' => '/api/v1/communities/'.$row->subject_id,
            'dating_match' => '/api/v1/me/dating/matches',
            'post_published' => '/api/v1/posts/'.$row->subject_id,
            'post_comment' => '/api/v1/posts/'.$row->post_id.'/comments',
            'community_comment' => '/api/v1/communities/'.$row->community_id.'/posts/'.$row->post_id.'/comments',
            'connection_request' => '/api/v1/me/connections?status=pending',
            default => '/api/v1/me/connections',
        };

        return ['id' => $row->id, 'category' => $row->category, 'path' => $path, 'read_at' => $row->read_at, 'created_at' => $row->created_at,
            ...($row->category === 'private_message' && $row->game_id !== null ? ['game_id' => $row->game_id] : [])];
    }

    public function items(int $viewer): Builder
    {
        return $this->visible($viewer)->select('notice.*')->selectSub(
            DB::table('private_messages')->whereColumn('private_messages.id', 'notice.subject_id')->select('conversation_id'),
            'conversation_id',
        )->selectSub(DB::table('private_messages as invitation')
            ->join('private_chat_games as game', function ($join): void {
                $join->on('game.conversation_id', '=', 'invitation.conversation_id')
                    ->on('game.invited_by', '=', 'invitation.sender_id')
                    ->on('game.invitation_id', '=', 'invitation.client_message_id');
            })
            ->whereColumn('invitation.id', 'notice.subject_id')->where('invitation.activity', 'game')
            ->where('game.status', 'pending')->whereNotNull('game.connection_id')->select('game.id'), 'game_id')
            ->selectSub(DB::table('post_comments')->whereColumn('post_comments.id', 'notice.subject_id')->select('post_id'), 'post_id')
            ->selectSub(DB::table('post_comments')->join('posts', 'posts.id', '=', 'post_comments.post_id')
                ->whereColumn('post_comments.id', 'notice.subject_id')->select('posts.community_id'), 'community_id');
    }
}
