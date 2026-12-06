<?php

namespace App\Modules\Messaging;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Identity\AccountPair;
use App\Modules\Notifications\NotificationInbox;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WriteConversations
{
    public function __construct(private ConversationAccess $access, private AccountPair $accounts, private NotificationInbox $notifications) {}

    public function start(User $actor, int $peerId): array
    {
        return $this->accounts->run($actor, $peerId, function (User $owner, User $peer): array {
            $this->access->requirePair($owner, $peer);
            $existing = $this->access->between($owner->id, $peer->id)->value('id');
            if ($existing !== null) {
                return [$existing, 200];
            }
            $id = DB::table('private_conversations')->insertGetId([
                'lower_user_id' => min($owner->id, $peer->id), 'higher_user_id' => max($owner->id, $peer->id),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('private_conversation_participants')->insert([
                ['conversation_id' => $id, 'user_id' => $owner->id],
                ['conversation_id' => $id, 'user_id' => $peer->id],
            ]);
            event(new ConversationChanged([$owner->id, $peer->id], 'conversation_updated'));

            return [$id, 201];
        }, 'peer_id');
    }

    public function send(User $actor, int $conversation, string $uuid, string $body, ?int $replyTo = null, ?string $activity = null, ?int $post = null): array
    {
        return $this->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $uuid, $body, $replyTo, $activity, $post): array {
            if ($post !== null) {
                $gists = app(ChatGistAccess::class);
                $source = $gists->source($post);
                abort_unless($source && $gists->visible($owner->id, $source) && $gists->visible($peer->id, $source), 404);
            }
            $old = $this->messages($conversation)->where('sender_id', $owner->id)->where('client_message_id', $uuid)->first();
            $cleared = (int) $this->participant($conversation, $owner->id)->value('cleared_through_message_id');
            if ($old) {
                if ($old->id <= $cleared || $old->deleted_at !== null || $old->type !== 'text' || $old->body !== $body
                    || ($old->reply_to_message_id === null ? null : (int) $old->reply_to_message_id) !== $replyTo
                    || $old->activity !== $activity || ($old->shared_post_id === null ? null : (int) $old->shared_post_id) !== $post) {
                    throw new ApiException(409, 'private_message_id_conflict', 'This message ID cannot be reused.');
                }

                return [$old, 200];
            }

            if ($replyTo !== null) {
                $parent = $this->messages($conversation)->where('id', $replyTo)->where('id', '>', $cleared)->whereNull('deleted_at');
                if (! config('communications.voice_enabled')) {
                    $parent->where('type', '<>', 'voice');
                }
                abort_unless($parent->exists(), 404);
            }

            return [$this->persist($owner, $peer, $conversation, $uuid, 'text', $body, replyTo: $replyTo, activity: $activity, post: $post), 201];
        });
    }

    public function voice(User $actor, int $conversation, string $uuid, string $hash, ?array $audio = null): ?array
    {
        return $this->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $uuid, $hash, $audio): ?array {
            abort_unless(config('messaging.enabled') && config('communications.voice_enabled'), 404);
            $old = $this->messages($conversation)->where('sender_id', $owner->id)->where('client_message_id', $uuid)->first();
            if ($old) {
                $cleared = (int) $this->participant($conversation, $owner->id)->value('cleared_through_message_id');
                if ($old->id <= $cleared || $old->deleted_at !== null || $old->type !== 'voice'
                    || DB::table('private_message_audio')->where('message_id', $old->id)->value('source_hash') !== $hash) {
                    throw new ApiException(409, 'private_message_id_conflict', 'This message ID cannot be reused.');
                }

                return [$old, 200];
            }
            if ($audio === null) {
                return null;
            }

            return [$this->persist($owner, $peer, $conversation, $uuid, 'voice', '', [...$audio, 'source_hash' => $hash]), 201];
        });
    }

    private function persist(User $owner, User $peer, int $conversation, string $uuid, string $type, string $body, ?array $audio = null, ?int $replyTo = null, ?string $activity = null, ?int $post = null): object
    {
        $message = $this->messages($conversation)->insertGetId([
            'conversation_id' => $conversation, 'sender_id' => $owner->id, 'client_message_id' => $uuid,
            'type' => $type, 'body' => $body, 'reply_to_message_id' => $replyTo, 'created_at' => now(),
            'activity' => $activity, 'shared_post_id' => $post,
        ]);
        if ($audio !== null) {
            DB::table('private_message_audio')->insert(['message_id' => $message, 'created_at' => now(), ...$audio]);
        }
        DB::table('private_conversations')->where('id', $conversation)->update(['last_message_id' => $message, 'updated_at' => now()]);
        $this->notifications->record($peer->id, $type === 'voice' ? 'voice_note' : 'private_message', $message);
        event(new ConversationChanged([$owner->id, $peer->id], 'message_persisted'));

        return $this->messages($conversation)->where('id', $message)->first();
    }

    public function delete(User $actor, int $conversation, int $message): void
    {
        $this->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $message): void {
            $query = $this->messages($conversation)->where('id', $message)->where('sender_id', $owner->id);
            abort_unless($query->exists(), 404);
            if ($query->whereNull('deleted_at')->update(['deleted_at' => now()])) {
                event(new ConversationChanged([$owner->id, $peer->id], 'message_removed'));
            }
        });
    }

    public function acknowledge(User $actor, int $conversation, int $message, bool $read): array
    {
        return $this->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $message, $read): array {
            $target = $this->messages($conversation)->where('id', $message)->where('sender_id', $peer->id);
            if (! config('communications.voice_enabled')) {
                $target->where('type', '<>', 'voice');
            }
            abort_unless($target->exists(), 404);
            $participant = $this->participant($conversation, $owner->id);
            $row = $participant->first();
            $delivered = max($row->last_delivered_id, $message);
            $lastRead = $read ? max($row->last_read_id, $message) : $row->last_read_id;
            if ($delivered !== $row->last_delivered_id || $lastRead !== $row->last_read_id) {
                $participant->update(['last_delivered_id' => $delivered, 'last_read_id' => $lastRead]);
                event(new ConversationChanged([$owner->id, $peer->id], $read ? 'read_updated' : 'delivery_updated'));
            }

            if ($read && $this->notifications->readConversationThrough($owner->id, $conversation, $peer->id, $message) > 0) {
                event(new ConversationChanged([$owner->id], 'notification_read'));
            }

            return ['last_delivered_id' => $delivered ?: null, 'last_read_id' => $lastRead ?: null];
        });
    }

    public function preference(User $actor, int $conversation, string $field, bool $value): array
    {
        return $this->locked($actor, $conversation, function (User $owner) use ($conversation, $field, $value): array {
            if ($this->participant($conversation, $owner->id)->where($field, ! $value)->update([$field => $value])) {
                event(new ConversationChanged([$owner->id], 'conversation_updated'));
            }

            return [$field => $value];
        });
    }

    public function clear(User $actor, int $conversation, int $through): void
    {
        $this->locked($actor, $conversation, function (User $owner) use ($conversation, $through): void {
            abort_unless($through === 0 || $this->messages($conversation)->where('id', $through)->exists(), 404);
            $updated = $this->participant($conversation, $owner->id)
                ->where(fn (Builder $marker) => $marker->whereNull('cleared_through_message_id')
                    ->orWhere('cleared_through_message_id', '<', $through))
                ->update(['cleared_through_message_id' => $through, 'archived' => false]);
            if ($updated) {
                event(new ConversationChanged([$owner->id], 'conversation_updated'));
            }
        });
    }

    public function locked(User $actor, int $conversation, Closure $operation): mixed
    {
        $row = $this->access->owned($actor->id)->where('conversations.id', $conversation)
            ->first(['conversations.lower_user_id', 'conversations.higher_user_id']);
        abort_if($row === null, 404);
        $peerId = $row->lower_user_id === $actor->id ? $row->higher_user_id : $row->lower_user_id;

        return $this->accounts->run($actor, $peerId, function (User $owner, User $peer) use ($conversation, $operation): mixed {
            $this->access->requirePair($owner, $peer);
            abort_unless($this->access->owned($owner->id)->where('conversations.id', $conversation)->exists(), 404);

            return $operation($owner, $peer);
        });
    }

    private function messages(int $id): Builder
    {
        return DB::table('private_messages')->where('conversation_id', $id);
    }

    private function participant(int $id, int $user): Builder
    {
        return DB::table('private_conversation_participants')->where('conversation_id', $id)->where('user_id', $user);
    }
}
