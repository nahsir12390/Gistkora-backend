<?php

namespace App\Modules\Messaging;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class SharedGistCollection
{
    public function __construct(
        private ConversationAccess $access,
        private WriteConversations $writer,
        private ChatGistAccess $gists,
    ) {}

    public function list(int $viewer, int $conversation, ?int $before): array
    {
        abort_unless($this->access->visible($viewer)->where('conversations.id', $conversation)->exists(), 404);
        $rows = DB::table('private_saved_gists as saved')
            ->leftJoin('user_profiles as profile', 'profile.user_id', '=', 'saved.saved_by_user_id')
            ->where('saved.conversation_id', $conversation)
            ->when($before !== null, fn ($query) => $query->where('saved.id', '<', $before))
            ->orderByDesc('saved.id')->limit(21)->get([
                'saved.id', 'saved.post_id', 'saved.saved_by_user_id', 'profile.display_name',
            ]);
        $items = $rows->take(20);
        $previews = $this->gists->previews($viewer, $items->pluck('post_id'));

        return [
            'items' => $items->map(fn (object $row): array => [
                'id' => $row->id,
                'saved_by' => $row->saved_by_user_id === $viewer ? 'You' : ($row->display_name ?: 'Your connection'),
                'gist' => $previews->get($row->post_id),
            ]),
            'next_before_id' => $rows->count() > 20 ? $items->last()->id : null,
        ];
    }

    public function save(User $actor, int $conversation, int $message): void
    {
        $this->writer->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $message): void {
            $cutoff = (int) DB::table('private_conversation_participants')->where('conversation_id', $conversation)
                ->where('user_id', $owner->id)->value('cleared_through_message_id');
            $post = DB::table('private_messages')->where('conversation_id', $conversation)
                ->where('id', $message)->where('id', '>', $cutoff)->whereNull('deleted_at')->where('activity', 'gist')
                ->value('shared_post_id');
            $source = $post === null ? null : $this->gists->source($post);
            abort_unless($source && $this->gists->visible($owner->id, $source) && $this->gists->visible($peer->id, $source), 404);
            if (DB::table('private_saved_gists')->insertOrIgnore([
                'conversation_id' => $conversation, 'post_id' => $post,
                'saved_by_user_id' => $owner->id, 'created_at' => now(),
            ])) {
                event(new ConversationChanged([$owner->id, $peer->id], 'conversation_updated'));
            }
        });
    }

    public function remove(User $actor, int $conversation, int $item): void
    {
        $this->writer->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $item): void {
            if (DB::table('private_saved_gists')->where('conversation_id', $conversation)->where('id', $item)->delete()) {
                event(new ConversationChanged([$owner->id, $peer->id], 'conversation_updated'));
            }
        });
    }
}
