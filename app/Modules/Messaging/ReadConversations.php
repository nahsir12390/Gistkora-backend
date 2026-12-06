<?php

namespace App\Modules\Messaging;

use App\Modules\Feed\FeedPage;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReadConversations
{
    public function __construct(private ConversationAccess $access, private FeedPage $pages) {}

    public function inbox(int $viewer, bool $archived, int $size, ?string $cursor, string $search = ''): array
    {
        $query = $this->summaries($viewer)->where('own.archived', $archived)
            ->where(fn (Builder $view) => $view->whereNull('own.cleared_through_message_id')
                ->orWhereColumn('conversations.last_message_id', '>', 'own.cleared_through_message_id'));
        $query->leftJoin('private_messages as preview_message', fn ($join) => $join
            ->on('preview_message.id', '=', 'conversations.last_message_id')
            ->on('preview_message.conversation_id', '=', 'conversations.id')
            ->whereNull('preview_message.deleted_at')
            ->whereRaw('preview_message.id > COALESCE(own.cleared_through_message_id, 0)'));
        $query->addSelect('preview_message.sender_id as preview_sender', 'preview_message.type as preview_type',
            'preview_message.activity as preview_activity', 'preview_message.body as preview_body');
        $search = mb_strtolower(trim($search));
        if ($search !== '') {
            $term = strtr(ltrim($search, '@'), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->where(function (Builder $matches) use ($search, $term): void {
                if (! str_starts_with($search, '@')) {
                    $matches->whereRaw("LOWER(peer_profile.display_name) LIKE ? ESCAPE '!'", ['%'.$term.'%']);
                }
                if ($term === '') {
                    $matches->whereRaw('1 = 0');

                    return;
                }
                $matches->orWhere(fn (Builder $handle) => $handle->where('peer_profile.visibility', 'public')
                    ->whereRaw("LOWER(peer_profile.username) LIKE ? ESCAPE '!'", [$term.'%']));
            });
        }
        $scope = $search === '' ? 'inbox-v1' : 'inbox-search:'.hash('sha256', $search);
        if ($cursor !== null) {
            try {
                $data = json_decode(Crypt::decryptString($cursor), true);
            } catch (DecryptException) {
                $data = null;
            }
            if (($data['scope'] ?? null) !== $scope || ($data['viewer'] ?? null) !== $viewer
                || ($data['archived'] ?? null) !== $archived || ! is_int($data['last'] ?? null)
                || ! is_int($data['id'] ?? null) || $data['last'] < 0 || $data['id'] < 1) {
                throw ValidationException::withMessages(['cursor' => 'The inbox cursor is invalid.']);
            }
            $query->where(fn (Builder $after) => $after->where('conversations.last_message_id', '<', $data['last'])
                ->orWhere(fn (Builder $tie) => $tie->where('conversations.last_message_id', $data['last'])->where('conversations.id', '<', $data['id'])));
        }
        $rows = $query->orderByDesc('conversations.last_message_id')->orderByDesc('conversations.id')->limit($size + 1)->get();
        $items = $rows->take($size);
        $last = $items->last();

        return [
            'items' => $items->map(fn (object $row): array => [
                ...$this->summary($row),
                'preview' => $this->preview($row, $viewer),
            ]),
            'next_cursor' => $rows->count() > $size ? Crypt::encryptString(json_encode([
                'scope' => $scope, 'viewer' => $viewer, 'archived' => $archived, 'last' => $last->last_message_id, 'id' => $last->id,
            ], JSON_THROW_ON_ERROR)) : null,
        ];
    }

    private function preview(object $row, int $viewer): ?array
    {
        if ($row->preview_type === null || ($row->preview_type === 'voice' && ! config('communications.voice_enabled'))) {
            return null;
        }
        $text = match ($row->preview_activity) {
            'topic' => 'Conversation starter',
            'gist' => 'Shared gist',
            'game' => 'Game invitation',
            default => $row->preview_type === 'voice' ? 'Voice note' : mb_substr(trim($row->preview_body ?? ''), 0, 100),
        };

        return ['text' => $text, 'outgoing' => (int) $row->preview_sender === $viewer];
    }

    public function detail(int $viewer, int $id): array
    {
        $row = $this->summaries($viewer)->where('conversations.id', $id)->first();
        abort_if($row === null, 404);

        return [
            ...$this->summary($row),
            'voice' => config('communications.voice_enabled') ? [
                'max_seconds' => config('communications.voice_max_seconds'),
                'max_bytes' => config('communications.voice_max_kib') * 1024,
            ] : null,
        ];
    }

    public function history(int $viewer, int $id, int $size, ?string $cursor, ?int $after): array
    {
        $visible = $this->access->visible($viewer)->where('conversations.id', $id);
        abort_unless($visible->exists(), 404);
        $messages = DB::table('private_messages')->where('conversation_id', $id)
            ->whereExists($visible->whereRaw('private_messages.id > COALESCE(own.cleared_through_message_id, 0)')->selectRaw('1'))
            ->select('id', 'conversation_id', 'sender_id', 'type', 'created_at', 'deleted_at', 'reply_to_message_id', 'activity', 'shared_post_id')
            ->selectRaw('CASE WHEN deleted_at IS NULL THEN body ELSE NULL END AS body');
        if (config('communications.voice_enabled')) {
            $messages->leftJoin('private_message_audio as audio', 'audio.message_id', '=', 'private_messages.id');
            $messages->select('private_messages.id', 'conversation_id', 'sender_id', 'type', 'private_messages.created_at', 'deleted_at', 'reply_to_message_id', 'activity', 'shared_post_id',
                'audio.duration_ms', 'audio.size_bytes', 'audio.mime_type')->selectRaw('CASE WHEN deleted_at IS NULL THEN body ELSE NULL END AS body');
        } else {
            $messages->where('type', '<>', 'voice');
        }
        if ($after === null) {
            $page = $this->pages->read($messages, 'private_messages.id', $viewer, 'private-messages:'.$id, $size, $cursor);
            $page['items'] = $this->withReplies($page['items'], $id, $viewer);

            return $page;
        }

        $rows = $messages->where('id', '>', $after)->orderBy('id')->limit($size + 1)->get();
        $items = $rows->take($size);

        return ['items' => $this->withReplies($items, $id, $viewer), 'next_after_id' => $items->last()?->id ?? $after, 'has_more' => $rows->count() > $size];
    }

    public function withReplies(Collection $rows, int $conversation, int $viewer): Collection
    {
        $targets = $rows->whereNull('deleted_at')->pluck('reply_to_message_id')->filter()->unique();
        $parents = $targets->isEmpty() ? collect() : DB::table('private_messages')
            ->where('conversation_id', $conversation)->whereIn('id', $targets)->whereNull('deleted_at')
            ->whereExists($this->access->visible($viewer)->where('conversations.id', $conversation)
                ->whereRaw('private_messages.id > COALESCE(own.cleared_through_message_id, 0)')->selectRaw('1'))
            ->when(! config('communications.voice_enabled'), fn ($query) => $query->where('type', '<>', 'voice'))
            ->get(['id', 'type', 'body', 'sender_id'])->keyBy('id');

        $gists = app(ChatGistAccess::class)->previews(
            $viewer, $rows->whereNull('deleted_at')->where('activity', 'gist')->pluck('shared_post_id')->filter()->unique(),
        );

        $gameMessages = $rows->whereNull('deleted_at')->where('activity', 'game')->pluck('id');
        $invitations = $gameMessages->isEmpty() ? collect() : DB::table('private_messages as invitation')
            ->join('private_chat_games as game', fn ($join) => $join
                ->on('game.conversation_id', '=', 'invitation.conversation_id')
                ->on('game.invited_by', '=', 'invitation.sender_id')
                ->on('game.invitation_id', '=', 'invitation.client_message_id'))
            ->whereIn('invitation.id', $gameMessages)->where('game.status', 'pending')
            ->whereExists($this->access->visible($viewer)->where('conversations.id', $conversation)
                ->whereColumn('conversations.id', 'invitation.conversation_id')->whereColumn('connections.id', 'game.connection_id')
                ->whereRaw('invitation.id > COALESCE(own.cleared_through_message_id, 0)')->selectRaw('1'))
            ->get(['invitation.id as message_id', 'game.id', 'game.revision', 'game.invited_by'])
            ->keyBy('message_id');

        return $rows->map(function (object $row) use ($parents, $gists, $invitations, $viewer): array {
            $message = $this->message($row);
            if ($invitation = $invitations->get($row->id)) {
                $message['game_invitation'] = [
                    'id' => $invitation->id, 'revision' => $invitation->revision,
                    'round' => 1, 'invited_by_you' => (int) $invitation->invited_by === $viewer,
                ];
            }
            if ($row->deleted_at === null && $row->activity === 'gist') {
                $message['gist'] = $gists->get($row->shared_post_id);
            }
            if ($row->deleted_at === null && $row->reply_to_message_id !== null) {
                $parent = $parents->get($row->reply_to_message_id);
                $message['reply_to'] = [
                    'id' => $row->reply_to_message_id,
                    'type' => $parent?->type ?? 'unavailable',
                    'sender_id' => $parent?->sender_id,
                    'preview' => $parent?->type === 'text' ? mb_substr($parent->body, 0, 140) : null,
                ];
            }

            return $message;
        });
    }

    public function message(object $row): array
    {
        $message = [
            'id' => $row->id, 'sender_id' => $row->sender_id, 'type' => $row->type,
            'body' => $row->deleted_at === null && $row->type === 'text' ? $row->body : null, 'created_at' => $row->created_at,
            'deleted' => $row->deleted_at !== null,
        ];
        if ($row->deleted_at === null && ($row->activity ?? null) !== null) {
            $message['activity'] = $row->activity;
        }
        if ($row->type === 'voice' && $row->deleted_at === null && isset($row->duration_ms)) {
            $message['audio'] = [
                'duration_ms' => $row->duration_ms, 'size_bytes' => $row->size_bytes, 'mime_type' => $row->mime_type,
                'path' => '/api/v1/conversations/'.$row->conversation_id.'/messages/'.$row->id.'/audio',
            ];
        }

        return $message;
    }

    private function summaries(int $viewer): Builder
    {
        $unread = DB::table('private_messages')->whereColumn('conversation_id', 'conversations.id')
            ->whereColumn('sender_id', 'peer.id')->whereColumn('id', '>', 'own.last_read_id')->whereNull('deleted_at')
            ->whereRaw('private_messages.id > COALESCE(own.cleared_through_message_id, 0)');
        if (! config('communications.voice_enabled')) {
            $unread->where('type', '<>', 'voice');
        }

        return $this->access->visible($viewer)
            ->join('private_conversation_participants as theirs', fn ($join) => $join->on('theirs.conversation_id', '=', 'conversations.id')->on('theirs.user_id', '=', 'peer.id'))
            ->leftJoin('user_profiles as peer_profile', 'peer_profile.user_id', '=', 'peer.id')
            ->select('peer_profile.display_name as peer_display_name', 'conversations.id', 'conversations.last_message_id', 'conversations.updated_at', 'peer.id as peer_id',
                'own.last_delivered_id', 'own.last_read_id', 'own.archived', 'own.muted', 'own.cleared_through_message_id',
                'theirs.last_delivered_id as peer_delivered_id', 'theirs.last_read_id as peer_read_id')
            ->selectSub($unread->selectRaw('COUNT(*)'), 'unread_count')
            ->selectRaw("CASE WHEN peer_profile.visibility = 'public' AND EXISTS (
                SELECT 1 FROM profile_photos WHERE user_profile_id = peer_profile.id
            ) THEN peer_profile.username END AS photo_username");
    }

    private function summary(object $row): array
    {
        return [
            'id' => $row->id, 'peer_id' => $row->peer_id, 'last_message_id' => $row->last_message_id > ($row->cleared_through_message_id ?? 0) ? $row->last_message_id : null,
            'cleared_through_message_id' => $row->cleared_through_message_id,
            'peer_display_name' => $row->peer_display_name,
            ...($row->photo_username === null ? [] : ['peer_photo_path' => '/api/v1/profiles/'.$row->photo_username.'/photo']),
            'text_max' => config('messaging.text_max'),
            'updated_at' => $row->updated_at, 'unread_count' => $row->unread_count,
            'archived' => (bool) $row->archived, 'muted' => (bool) $row->muted,
            'receipts' => [
                'last_delivered_id' => $row->last_delivered_id ?: null, 'last_read_id' => $row->last_read_id ?: null,
                'peer_delivered_id' => $row->peer_delivered_id ?: null, 'peer_read_id' => $row->peer_read_id ?: null,
            ],
        ];
    }
}
