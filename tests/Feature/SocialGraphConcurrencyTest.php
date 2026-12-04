<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\IsolatedDatabaseTestCase;
use Tests\TestDatabase;

class SocialGraphConcurrencyTest extends IsolatedDatabaseTestCase
{
    public static function races(): array
    {
        return [
            'duplicate' => ['request', false, ['outgoing_pending', 'outgoing_pending'], 1],
            'crossed' => ['request', true, ['incoming_connection_request', 'outgoing_pending'], 1],
            'block versus request' => ['block', true, null, 0],
            'concurrent retries during cooldown' => ['cooldown', false, ['connection_request_cooldown', 'connection_request_cooldown'], 0],
            'duplicate dating opt-in' => ['dating', false, ['opted_in', 'opted_in'], 0],
            'simultaneous mutual likes' => ['like', true, ['liked', 'matched'], 0],
            'block versus dating like' => ['block-like', true, null, 0],
            'duplicate community join' => ['community-join', false, ['active', 'active'], 0],
            'concurrent room submission' => ['room-send', false, ['201', '200'], 0],
            'concurrent private retry' => ['private-send', false, ['201', '200'], 0],
            'simultaneous private messages' => ['private-send', true, ['201', '201'], 0],
            'simultaneous game choices' => ['game-submit', true, ['waiting', 'revealed'], 0],
            'block versus private message' => ['private-block', true, null, 0],
        ];
    }

    #[DataProvider('races')]
    public function test_concurrent_pair_operations_are_serialized(string $secondOperation, bool $reverse, ?array $expected, int $remaining): void
    {
        config(['database.connections.graph_fixtures' => config('database.connections.auth_testing')]);
        $fixtures = TestDatabase::verified('graph_fixtures');

        $ids = [];
        $workers = [];
        try {
            // Commit only these fixtures so the independent worker connections can see them.
            foreach (range(1, 2) as $index) {
                $fixture = (string) Str::uuid();
                $ids[] = $id = $fixtures->table('users')->insertGetId([
                    'name' => 'Race fixture',
                    'email' => $fixture.'@example.test',
                    'adult_eligibility_status' => 'verified',
                    'dating_birth_date' => now()->subYears(26)->toDateString(),
                    'dating_location' => 'Ikeja, Lagos',
                ]);
                $fixtures->table('user_profiles')->insert([
                    'user_id' => $id,
                    'username' => 'race_'.$id,
                    'display_name' => 'Race fixture',
                    'visibility' => 'public',
                ]);
            }
            [$first, $second] = $ids;
            $conversation = null;
            if (in_array($secondOperation, ['private-send', 'private-block', 'game-submit'], true)) {
                $pair = ['lower_user_id' => $first, 'higher_user_id' => $second];
                $connection = $fixtures->table('connections')->insertGetId([...$pair, 'requester_id' => $first, 'status' => 'accepted']);
                $conversation = $fixtures->table('private_conversations')->insertGetId($pair);
                foreach ($ids as $id) {
                    $fixtures->table('private_conversation_participants')->insert(['conversation_id' => $conversation, 'user_id' => $id]);
                }
                if ($secondOperation === 'game-submit') {
                    $fixtures->table('private_chat_games')->insert([
                        'conversation_id' => $conversation, 'connection_id' => $connection, 'invited_by' => $first,
                        'invitation_id' => (string) Str::uuid(), 'kind' => 'guess-my-answer',
                        'status' => 'active', 'revision' => 1,
                        'state' => json_encode([
                            'round' => 1, 'guest' => $second, 'offset' => 0, 'submissions' => [], 'scores' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]);
                }
            }
            $community = in_array($secondOperation, ['community-join', 'room-send'], true) ? $fixtures->table('communities')->insertGetId([
                'owner_id' => $second, 'name' => 'Race fixture', 'slug' => 'race-'.$second,
                'status' => 'active', 'visibility' => 'public', 'membership_policy' => 'open',
            ]) : null;
            $room = null;
            if ($secondOperation === 'room-send') {
                $fixtures->table('community_memberships')->insert(['community_id' => $community, 'user_id' => $first, 'status' => 'active']);
                $room = $fixtures->table('community_rooms')->insertGetId(['community_id' => $community, 'name' => 'General', 'slug' => 'general']);
            }
            $isMatchingRace = in_array($secondOperation, ['like', 'block-like'], true);
            if ($isMatchingRace) {
                $intention = $fixtures->table('dating_intentions')->min('id');
                foreach ($ids as $id) {
                    $fixtures->table('dating_profiles')->insert([
                        'user_id' => $id, 'dating_intention_id' => $intention, 'biography' => 'Ready',
                        'participation' => 'active', 'visibility' => 'discoverable',
                    ]);
                }
            }
            if ($secondOperation === 'cooldown') {
                $fixtures->table('relationship_events')->insert([
                    'actor_id' => $second, 'peer_id' => $first, 'event' => 'connection_rejected', 'created_at' => now(),
                ]);
            }
            $fixtures->beginTransaction();
            $fixtures->table('users')->where('id', $first)->lockForUpdate()->first();

            $firstAction = match (true) {
                $secondOperation === 'game-submit' => 'game-submit',
                $conversation !== null => 'private-send',
                $community !== null => $secondOperation,
                $isMatchingRace => 'like',
                $secondOperation === 'dating' => 'dating',
                default => 'request',
            };
            $workers[] = $this->worker($firstAction, $first, $conversation ?? $room ?? $community ?? $second);
            $workers[] = $secondOperation === 'private-block'
                ? $this->worker('block', $second, $first)
                : $this->worker($secondOperation, $reverse ? $second : $first, $conversation ?? $room ?? $community ?? ($reverse ? $first : $second));
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')), $worker->getErrorOutput());
            }
            $fixtures->commit();

            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $results[] = trim(str_replace('ready', '', $worker->getOutput()));
            }
            if ($expected !== null) {
                $this->assertEqualsCanonicalizing($expected, $results);
            } else {
                $this->assertContains($results[0], ['http_404', $conversation !== null ? '201' : ($isMatchingRace ? 'liked' : 'outgoing_pending')]);
                $this->assertSame('blocked', $results[1]);
                $this->assertTrue($fixtures->table('user_blocks')->where('blocker_id', $second)->where('blocked_id', $first)->exists());
            }
            $this->assertSame($remaining, $fixtures->table('connections')
                ->where('lower_user_id', $first)->where('higher_user_id', $second)->where('status', 'pending')->count());
            $this->assertSame($conversation !== null && $secondOperation !== 'private-block' ? 1 : $remaining, $fixtures->table('connections')
                ->where('lower_user_id', $first)->where('higher_user_id', $second)->count());
            $requestedEvents = $fixtures->table('relationship_events')->where('event', 'connection_requested')
                ->whereIn('actor_id', $ids)->whereIn('peer_id', $ids)->count();
            $this->assertSame($expected === null ? (int) ($results[0] === 'outgoing_pending') : $remaining, $requestedEvents);
            if ($secondOperation === 'dating') {
                $this->assertSame(1, $fixtures->table('dating_profiles')->where('user_id', $first)
                    ->where('participation', 'active')->where('visibility', 'hidden')->count());
            }
            if ($isMatchingRace) {
                $mutual = $secondOperation === 'like';
                $this->assertSame($mutual ? 1 : 0, $fixtures->table('dating_matches')
                    ->where('lower_user_id', $first)->where('higher_user_id', $second)->count());
                $this->assertSame($mutual ? 2 : 0, $fixtures->table('dating_interactions')
                    ->whereIn('actor_id', $ids)->whereIn('target_id', $ids)->where('active_slot', 1)->count());
            }
            if ($community !== null) {
                $this->assertSame(1, $fixtures->table('community_memberships')->where('community_id', $community)->where('user_id', $first)->count());
            }
            if ($room !== null) {
                $this->assertSame(1, $fixtures->table('room_messages')->where('room_id', $room)->count());
            }
            if ($secondOperation === 'game-submit') {
                $game = $fixtures->table('private_chat_games')->where('conversation_id', $conversation)->first();
                $state = json_decode($game->state, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(3, $game->revision);
                $this->assertCount(2, $state['submissions']);
                $this->assertSame(1, $state['scores'][$first]);
                $this->assertSame(1, $state['scores'][$second]);
            } elseif ($conversation !== null) {
                $messages = $fixtures->table('private_messages')->where('conversation_id', $conversation);
                $expectedMessages = $secondOperation === 'private-block' ? (int) ($results[0] === '201') : ($reverse ? 2 : 1);
                $this->assertSame($expectedMessages, $messages->count());
                $this->assertSame($messages->max('id') ?? 0,
                    $fixtures->table('private_conversations')->where('id', $conversation)->value('last_message_id'));
            }
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            if ($fixtures->transactionLevel() > 0) {
                $fixtures->rollBack();
            }
            $fixtures->table('users')->whereIn('id', $ids)->delete();
            DB::purge('graph_fixtures');
        }
    }

    private function worker(string $action, int $actorId, int $peerId): Process
    {
        return new Process(
            [PHP_BINARY, 'tests/Fixtures/social-graph-worker.php', $action, (string) $actorId, (string) $peerId],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'none', 'CONNECTION_REJECTION_COOLDOWN_SECONDS' => '86400'],
            timeout: 20,
        );
    }
}
