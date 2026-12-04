<?php

namespace App\Modules\Messaging;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PrivateChatGames
{
    public const KINDS = ['truth-or-dare', 'guess-my-answer'];

    private const TRUTHS = [
        'What simple thing makes you feel at home?',
        'What compliment do you still remember?',
        'What is something you would like to try this year?',
    ];

    private const DARES = [
        'Describe your weekend using only three emojis.',
        'Invent a name for a fictional food truck and share it.',
        'Write a two-line poem about being stuck in traffic.',
    ];

    private const GUESSES = [
        ['What is your ideal free afternoon?', ['Explore somewhere new', 'A quiet afternoon at home', 'Catch up with friends']],
        ['What would you bring to a class picnic?', ['A homemade meal', 'A playlist', 'A game everyone can play']],
        ['What makes a story memorable to you?', ['A clever twist', 'A character I relate to', 'A world I can get lost in']],
    ];

    public function __construct(private ConversationAccess $access, private WriteConversations $writer) {}

    public function current(int $viewer, int $conversation): ?array
    {
        $connection = $this->connection($viewer, $conversation);
        $game = $this->games($conversation)->where('connection_id', $connection)->orderByDesc('id')->first();

        return $game === null ? null : $this->presentation($game, $viewer);
    }

    public function invite(User $actor, int $conversation, string $kind, string $request): array
    {
        return $this->writer->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $kind, $request): array {
            $connection = $this->connection($owner->id, $conversation);
            $existing = $this->games($conversation)->where('invited_by', $owner->id)->where('invitation_id', $request)->first();
            if ($existing !== null) {
                abort_unless($existing->kind === $kind && (int) $existing->connection_id === $connection, 409);

                return $this->presentation($existing, $owner->id);
            }
            abort_if($this->games($conversation)->where('connection_id', $connection)->whereIn('status', ['pending', 'active'])->exists(), 409);
            $id = $this->games($conversation)->insertGetId([
                'conversation_id' => $conversation, 'invited_by' => $owner->id, 'invitation_id' => $request,
                'connection_id' => $connection,
                'kind' => $kind, 'status' => 'pending', 'state' => json_encode([
                    'round' => 1, 'guest' => $peer->id, 'offset' => random_int(0, count(self::GUESSES) - 1),
                    'submissions' => [], 'scores' => [],
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $label = $kind === 'truth-or-dare' ? 'Truth or Dare' : 'Guess My Answer';
            $this->writer->send($owner, $conversation, $request, 'Game invitation: '.$label, activity: 'game');

            return $this->presentation($this->games($conversation)->where('id', $id)->first(), $owner->id);
        });
    }

    public function command(User $actor, int $conversation, int $id, array $input): array
    {
        return $this->writer->locked($actor, $conversation, function (User $owner, User $peer) use ($conversation, $id, $input): array {
            $connection = $this->connection($owner->id, $conversation);
            $game = $this->games($conversation)->where('connection_id', $connection)->where('id', $id)->first();
            abort_if($game === null, 404);
            $request = strtolower($input['request_id']);
            $action = $input['action'];
            $fingerprint = hash('sha256', json_encode([
                $action, $input['revision'], $input['round'], $input['answer'] ?? null,
                $input['prediction'] ?? null, $input['text'] ?? null,
            ], JSON_THROW_ON_ERROR));
            $commands = DB::table('private_game_commands')->where('game_id', $id)->where('user_id', $owner->id);
            if (($previous = $commands->where('request_id', $request)->value('fingerprint')) !== null) {
                abort_unless($previous === $fingerprint, 409);

                return $this->presentation($game, $owner->id);
            }

            $state = $this->state($game);
            abort_unless((int) $input['round'] === $state['round'], 409);
            if ($action !== 'submit') {
                abort_unless((int) $input['revision'] === (int) $game->revision, 409);
            }
            $game->status = $this->transition($game, $state, $owner->id, $input);
            if ($action === 'answer') {
                abort_if(blank($input['text'] ?? null), 422);
                $this->writer->send($owner, $conversation, $request, $input['text'], activity: 'game-answer');
            }
            $game->state = json_encode($state, JSON_THROW_ON_ERROR);
            $game->revision++;
            $this->games($conversation)->where('id', $id)->update([
                'status' => $game->status, 'state' => $game->state, 'revision' => $game->revision, 'updated_at' => now(),
            ]);
            DB::table('private_game_commands')->insert([
                'game_id' => $id, 'user_id' => $owner->id, 'request_id' => $request, 'fingerprint' => $fingerprint,
            ]);
            event(new ConversationChanged([$owner->id, $peer->id], 'conversation_updated'));

            return $this->presentation($game, $owner->id);
        });
    }

    private function transition(object $game, array &$state, int $viewer, array $input): string
    {
        $action = $input['action'];
        $inviter = (int) $game->invited_by;
        if ($game->status === 'pending') {
            return match ($action) {
                'accept' => $viewer !== $inviter ? 'active' : abort(403),
                'decline' => $viewer !== $inviter ? 'declined' : abort(403),
                'cancel' => $viewer === $inviter ? 'cancelled' : abort(403),
                default => abort(409),
            };
        }
        abort_unless($game->status === 'active', 409);
        if ($action === 'end') {
            unset($state['submissions']);

            return 'ended';
        }
        if ($game->kind === 'truth-or-dare') {
            abort_unless($viewer === $this->turn($game, $state), 403);
            if (in_array($action, ['truth', 'dare'], true) && ! isset($state['choice'])) {
                $state['choice'] = $action;

                return 'active';
            }
            abort_unless($action === 'skip' || ($action === 'answer' && isset($state['choice'])), 409);
            unset($state['choice']);
        } else {
            if ($action === 'submit') {
                abort_if(isset($state['submissions'][$viewer]), 409);
                abort_unless(isset($input['answer'], $input['prediction']), 422);
                $state['submissions'][$viewer] = ['answer' => (int) $input['answer'], 'prediction' => (int) $input['prediction']];
                if (count($state['submissions']) === 2) {
                    foreach ($state['submissions'] as $id => $submission) {
                        $peer = (int) $id === $inviter ? $state['guest'] : $inviter;
                        $state['scores'][$id] = ($state['scores'][$id] ?? 0)
                            + (int) ($submission['prediction'] === $state['submissions'][$peer]['answer']);
                    }
                }

                return 'active';
            }
            abort_unless($action === 'next' && count($state['submissions']) === 2, 409);
            if ($state['round'] < count(self::GUESSES)) {
                $state['submissions'] = [];
            }
        }
        if ($state['round'] === count(self::GUESSES)) {
            return 'completed';
        }
        $state['round']++;

        return 'active';
    }

    private function presentation(object $game, int $viewer): array
    {
        $state = $this->state($game);
        $inviter = (int) $game->invited_by;
        $peer = $viewer === $inviter ? $state['guest'] : $inviter;
        $base = [
            'id' => (int) $game->id, 'kind' => $game->kind, 'status' => $game->status,
            'revision' => (int) $game->revision, 'round' => $state['round'], 'rounds' => count(self::GUESSES),
            'invited_by_you' => $viewer === $inviter,
        ];
        if (! in_array($game->status, ['active', 'completed'], true)) {
            return $base;
        }
        $index = ($state['round'] - 1 + $state['offset']) % count(self::GUESSES);
        if ($game->kind === 'truth-or-dare') {
            $choice = $state['choice'] ?? null;

            return [...$base, 'your_turn' => $viewer === $this->turn($game, $state), 'choice' => $choice,
                'prompt' => $choice === null ? null : ($choice === 'truth' ? self::TRUTHS[$index] : self::DARES[$index])];
        }
        $submissions = $state['submissions'];
        $revealed = count($submissions) === 2;

        return [...$base, 'prompt' => self::GUESSES[$index][0], 'options' => self::GUESSES[$index][1],
            'submitted' => isset($submissions[$viewer]), 'revealed' => $revealed,
            'you' => $revealed ? $submissions[$viewer] : null,
            'peer' => $revealed ? $submissions[$peer] : null,
            'score' => ['you' => $state['scores'][$viewer] ?? 0, 'peer' => $state['scores'][$peer] ?? 0]];
    }

    private function turn(object $game, array $state): int
    {
        return $state['round'] % 2 === 1 ? (int) $game->invited_by : (int) $state['guest'];
    }

    private function state(object $game): array
    {
        return json_decode($game->state, true, flags: JSON_THROW_ON_ERROR);
    }

    private function games(int $conversation): Builder
    {
        return DB::table('private_chat_games')->where('conversation_id', $conversation);
    }

    private function connection(int $viewer, int $conversation): int
    {
        $id = $this->access->visible($viewer)->where('conversations.id', $conversation)->value('connections.id');
        abort_if($id === null, 404);

        return (int) $id;
    }
}
