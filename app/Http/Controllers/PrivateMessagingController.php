<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Feed\FeedPage;
use App\Modules\Messaging\Audio\VoiceNotes;
use App\Modules\Messaging\ConversationAccess;
use App\Modules\Messaging\ConversationTopics;
use App\Modules\Messaging\ConversationTyping;
use App\Modules\Messaging\PrivateChatGames;
use App\Modules\Messaging\ReadConversations;
use App\Modules\Messaging\ReportPrivateMessage;
use App\Modules\Messaging\SharedGistCollection;
use App\Modules\Messaging\WriteConversations;
use App\Modules\Realtime\ReverbChannelSigner;
use App\Modules\Safety\ReportUser;
use App\Modules\SocialGraph\SocialGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PrivateMessagingController
{
    public function __construct(private ReadConversations $reader, private WriteConversations $writer) {}

    public function index(Request $request): JsonResponse
    {
        [$size, $cursor] = $this->page($request);
        $input = $request->validate([
            'archived' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'required', 'string', 'max:80'],
        ]);

        return $this->json($this->reader->inbox($request->user()->id, (bool) ($input['archived'] ?? false), $size, $cursor, $input['search'] ?? ''));
    }

    public function start(Request $request): JsonResponse
    {
        $input = $request->validate(['peer_id' => ['required', 'integer', 'min:1']]);
        [$id, $status] = $this->writer->start($request->user(), (int) $input['peer_id']);

        return $this->json($this->reader->detail($request->user()->id, $id), $status);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->json($this->reader->detail($request->user()->id, $this->id($request)));
    }

    public function typing(Request $request, ConversationAccess $access): Response
    {
        abort_unless(config('messaging.realtime'), 404);
        $id = $this->id($request);
        $peer = $access->visible($request->user()->id)->where('conversations.id', $id)->value('peer.id');
        abort_if($peer === null, 404);

        event(new ConversationTyping((int) $peer, $id));

        return response()->noContent();
    }

    public function history(Request $request): JsonResponse
    {
        [$size, $cursor] = $this->page($request);
        $input = $request->validate(['after_id' => ['sometimes', 'required', 'integer', 'min:0']]);
        if ($cursor !== null && isset($input['after_id'])) {
            throw ValidationException::withMessages(['cursor' => 'Choose a cursor or an after_id.']);
        }

        return $this->json($this->reader->history(
            $request->user()->id, $this->id($request), $size, $cursor, isset($input['after_id']) ? (int) $input['after_id'] : null,
        ));
    }

    public function send(Request $request): JsonResponse
    {
        $input = $request->validate([
            'type' => ['sometimes', 'required', 'string', 'in:text'],
            'client_message_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'max:'.config('messaging.text_max')],
            'reply_to_message_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        if (blank($input['body'])) {
            throw ValidationException::withMessages(['body' => 'Enter a message.']);
        }
        $id = $this->id($request);
        [$message, $status] = $this->writer->send(
            $request->user(), $id, strtolower($input['client_message_id']), $input['body'],
            isset($input['reply_to_message_id']) ? (int) $input['reply_to_message_id'] : null,
        );

        return $this->json(['conversation_id' => $id, 'message' => $this->reader->withReplies(
            collect([$message]), $id, $request->user()->id,
        )->first()], $status);
    }

    public function topics(Request $request, ConversationAccess $access, ConversationTopics $topics): JsonResponse
    {
        abort_unless($access->visible($request->user()->id)->where('conversations.id', $this->id($request))->exists(), 404);

        return $this->json(['items' => $topics->categories()]);
    }

    public function shareTopic(Request $request, ConversationTopics $topics): JsonResponse
    {
        $input = $request->validate([
            'topic_id' => ['required', 'string', 'max:60'],
            'client_message_id' => ['required', 'uuid'],
        ]);
        $id = $this->id($request);
        [$message, $status] = $this->writer->send(
            $request->user(), $id, strtolower($input['client_message_id']), $topics->question($input['topic_id']), activity: 'topic',
        );

        return $this->json(['conversation_id' => $id, 'message' => $this->reader->message($message)], $status);
    }

    public function shareGist(Request $request): JsonResponse
    {
        $input = $request->validate([
            'post_id' => ['required', 'integer', 'min:1'],
            'client_message_id' => ['required', 'uuid'],
            'body' => ['nullable', 'string', 'max:'.config('messaging.text_max')],
        ]);
        $id = $this->id($request);
        [$message, $status] = $this->writer->send(
            $request->user(), $id, strtolower($input['client_message_id']), $input['body'] ?? '',
            activity: 'gist', post: (int) $input['post_id'],
        );

        return $this->json(['conversation_id' => $id, 'message' => $this->reader->withReplies(
            collect([$message]), $id, $request->user()->id,
        )->first()], $status);
    }

    public function shareTargets(Request $request, SocialGraph $graph, FeedPage $pages): JsonResponse
    {
        $input = $request->validate(['search' => ['sometimes', 'required', 'string', 'max:80']]);
        [$size, $cursor] = $this->page($request);
        $viewer = $request->user()->id;
        $query = $graph->connections($viewer, 'accepted')->reorder()
            ->leftJoin('user_profiles as profile', fn ($join) => $join
                ->on('profile.user_id', '=', 'edges.user_id')->where('profile.visibility', 'public'))
            ->select('edges.connection_id as id', 'edges.user_id', 'profile.username', 'profile.display_name');
        if (isset($input['search'])) {
            $pattern = '%'.strtr(mb_strtolower(ltrim($input['search'], '@')), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($matches) => $matches->whereRaw("LOWER(profile.username) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(profile.display_name) LIKE ? ESCAPE '!'", [$pattern]));
        }

        return $this->json($pages->read(
            $query, 'edges.connection_id', $viewer, 'chat-share:'.hash('sha256', $input['search'] ?? ''), $size, $cursor,
        ));
    }

    public function shareCommunities(Request $request, ConversationAccess $access, CommunityAccess $communities, FeedPage $pages): JsonResponse
    {
        [$size, $cursor] = $this->page($request);
        $viewer = $request->user()->id;
        $conversation = $this->id($request);
        $peer = $access->visible($viewer)->where('conversations.id', $conversation)->value('peer.id');
        abort_if($peer === null, 404);
        $query = $communities->visible($viewer)
            ->whereIn('communities.id', $communities->visible($peer)->select('communities.id'))
            ->select('communities.id', 'communities.name');

        return $this->json($pages->read($query, 'communities.id', $viewer, 'chat-communities:'.$conversation, $size, $cursor));
    }

    public function savedGists(Request $request, SharedGistCollection $collection): JsonResponse
    {
        $input = $request->validate(['before_id' => ['sometimes', 'required', 'integer', 'min:1']]);

        return $this->json($collection->list(
            $request->user()->id, $this->id($request), isset($input['before_id']) ? (int) $input['before_id'] : null,
        ));
    }

    public function saveGist(Request $request, SharedGistCollection $collection): Response
    {
        $collection->save($request->user(), $this->id($request), (int) $request->route('message'));

        return response()->noContent();
    }

    public function removeSavedGist(Request $request, SharedGistCollection $collection): Response
    {
        $collection->remove($request->user(), $this->id($request), (int) $request->route('item'));

        return response()->noContent();
    }

    public function game(Request $request, PrivateChatGames $games): JsonResponse
    {
        return $this->json(['game' => $games->current($request->user()->id, $this->id($request))]);
    }

    public function inviteGame(Request $request, PrivateChatGames $games): JsonResponse
    {
        $input = $request->validate([
            'kind' => ['required', Rule::in(PrivateChatGames::KINDS)],
            'request_id' => ['required', 'uuid'],
        ]);

        return $this->json(['game' => $games->invite(
            $request->user(), $this->id($request), $input['kind'], strtolower($input['request_id']),
        )]);
    }

    public function gameCommand(Request $request, PrivateChatGames $games): JsonResponse
    {
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'revision' => ['required', 'integer', 'min:0'],
            'round' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['accept', 'decline', 'cancel', 'end', 'truth', 'dare', 'skip', 'answer', 'submit', 'next'])],
            'answer' => ['required_if:action,submit', 'integer', 'between:0,2'],
            'prediction' => ['required_if:action,submit', 'integer', 'between:0,2'],
            'text' => ['required_if:action,answer', 'string', 'max:'.config('messaging.text_max')],
        ]);

        return $this->json(['game' => $games->command($request->user(), $this->id($request), (int) $request->route('game'), $input)]);
    }

    public function clear(Request $request): Response
    {
        $input = $request->validate(['through_message_id' => ['required', 'integer', 'min:0']]);
        $this->writer->clear($request->user(), $this->id($request), (int) $input['through_message_id']);

        return response()->noContent();
    }

    public function delete(Request $request): Response
    {
        $this->writer->delete($request->user(), $this->id($request), (int) $request->route('message'));

        return response()->noContent();
    }

    public function sendVoice(Request $request, VoiceNotes $voices): JsonResponse
    {
        abort_unless(config('communications.voice_enabled'), 404);
        $input = $request->validate([
            'client_message_id' => ['required', 'uuid'],
            'audio' => ['required', 'file', 'max:'.config('communications.voice_max_kib')],
        ]);
        $id = $this->id($request);
        [$message, $status] = $voices->send($request->user(), $id, strtolower($input['client_message_id']), $input['audio']);

        return $this->json(['conversation_id' => $id, 'message' => $this->reader->message($message), 'receipts' => $this->reader->detail($request->user()->id, $id)['receipts']], $status);
    }

    public function audio(Request $request, VoiceNotes $voices): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless(config('communications.voice_enabled'), 404);

        return $voices->playback($request->user()->id, $this->id($request), (int) $request->route('message'));
    }

    public function receipt(Request $request): JsonResponse
    {
        $input = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);

        return $this->json($this->writer->acknowledge($request->user(), $this->id($request), (int) $input['message_id'], $request->route('receipt') === 'read'));
    }

    public function preference(Request $request): JsonResponse
    {
        $field = $request->route('preference') === 'archive' ? 'archived' : 'muted';
        $input = $request->validate([$field => ['required', 'boolean:strict']]);

        return $this->json($this->writer->preference($request->user(), $this->id($request), $field, $input[$field]));
    }

    public function report(Request $request, ReportPrivateMessage $reports): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', Rule::in(ReportUser::REASONS)]]);
        $reports->submit($request->user(), $this->id($request), (int) $request->route('message'), $input['reason']);

        return $this->json(['received' => true], 202);
    }

    public function authorizeChannel(Request $request, ReverbChannelSigner $signer): JsonResponse
    {
        $input = $request->validate([
            'socket_id' => ['required', 'string', ReverbChannelSigner::SOCKET_RULE],
            'channel_name' => ['required', 'string', 'regex:/\Aprivate-messaging\.users\.[1-9][0-9]{0,17}\z/'],
        ]);
        abort_unless($input['channel_name'] === 'private-messaging.users.'.$request->user()->id, 403);

        return $signer->sign($request, 'messaging.users.{account}', fn (User $user, string $account): bool => (string) $user->id === $account && $user->canAccessAdultFeatures() && config('messaging.enabled'), 'messaging_broadcast_unavailable');
    }

    private function id(Request $request): int
    {
        return (int) $request->route('conversation');
    }

    private function page(Request $request): array
    {
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
        ]);

        return [(int) ($input['per_page'] ?? 30), $input['cursor'] ?? null];
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return ApiResponse::success($data, $status)->header('Cache-Control', 'no-store');
    }
}
