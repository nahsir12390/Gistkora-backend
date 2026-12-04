<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Messaging\ConversationChanged;
use App\Modules\Messaging\ConversationTyping;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\IsolatedDatabaseTestCase;

class PrivateMessagingTest extends IsolatedDatabaseTestCase
{
    private const ROOT = '/api/v1/conversations';

    public function test_flag_and_current_connection_are_required_and_creation_is_idempotent(): void
    {
        config(['messaging.enabled' => false]);
        $a = $this->adult();
        $b = $this->adult();
        $input = ['peer_id' => $b->id];
        $this->postJson(self::ROOT, $input)->assertUnauthorized();
        $headers = $this->headers($a);
        $this->postJson(self::ROOT, $input, $headers)->assertNotFound();
        config(['messaging.enabled' => true]);
        $pair = ['lower_user_id' => $a->id, 'higher_user_id' => $b->id];
        DB::table('follows')->insert(['follower_id' => $a->id, 'followed_id' => $b->id, 'created_at' => now()]);
        DB::table('dating_matches')->insert([...$pair, 'matched_at' => now()]);
        $this->postJson(self::ROOT, $input, $headers)->assertNotFound();
        $this->postJson(self::ROOT, ['peer_id' => $a->id], $headers)->assertUnprocessable();
        $b->profile()->create([
            'display_name' => 'Dating test peer',
            'username' => 'private_chat_peer',
            'bio' => 'Private biography',
            'visibility' => 'private',
        ]);
        $this->connect($a, $b);
        $id = $this->postJson(self::ROOT, $input, $headers)->assertCreated()
            ->assertJsonPath('data.peer_id', $b->id)->assertJsonPath('data.peer_display_name', 'Dating test peer')->json('data.id');
        $this->getJson(self::ROOT.'/'.$id, $headers)->assertOk()
            ->assertJsonPath('data.peer_display_name', 'Dating test peer')
            ->assertJsonPath('data.text_max', config('messaging.text_max'))
            ->assertJsonMissingPath('data.username')
            ->assertJsonMissingPath('data.bio')
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.photo');
        $this->getJson('/api/v1/me/conversations', $headers)->assertOk()
            ->assertJsonPath('data.items.0.peer_display_name', 'Dating test peer');
        $this->getJson('/api/v1/profiles/private_chat_peer', $headers)->assertNotFound();
        $this->postJson(self::ROOT, ['peer_id' => $a->id], $this->headers($b))->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('private_conversations', 1);
        $this->assertDatabaseCount('private_conversation_participants', 2);
        $this->getJson(self::ROOT.'/'.$id, $this->headers($this->adult()))->assertNotFound();
    }

    public function test_text_validation_idempotent_send_tombstones_and_history(): void
    {
        config(['messaging.enabled' => true, 'messaging.text_max' => 10]);
        $a = $this->adult();
        $b = $this->adult();
        $id = $this->conversation($a, $b);
        $url = self::ROOT.'/'.$id.'/messages';
        $headers = $this->headers($a);
        $payload = $this->payload('First');
        $this->postJson($url, [...$payload, 'type' => 'voice'], $headers)->assertUnprocessable();
        $this->postJson($url, [...$payload, 'body' => ' '], $headers)->assertUnprocessable();
        $this->postJson($url, [...$payload, 'body' => str_repeat('x', 11)], $headers)->assertUnprocessable();
        $first = $this->postJson($url, [...$payload, 'sender_id' => $b->id], $headers)->assertCreated()
            ->assertJsonPath('data.message.sender_id', $a->id)->json('data.message.id');
        $second = $this->postJson($url, $this->payload('Second'), $headers)->assertCreated()->json('data.message.id');
        $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('data.message.id', $first);
        $this->postJson($url, [...$payload, 'body' => 'Other'], $headers)->assertConflict();
        $cursor = $this->getJson($url.'?per_page=1', $headers)->assertJsonPath('data.items.0.id', $second)->json('data.next_cursor');
        $this->getJson($url.'?cursor='.rawurlencode($cursor), $headers)->assertJsonPath('data.items.0.id', $first);
        $this->getJson($url.'?per_page=1&after_id='.$first, $headers)->assertJsonPath('data.next_after_id', $second)->assertJsonPath('data.has_more', false);
        $this->deleteJson($url.'/'.$first, [], $this->headers($b))->assertNotFound();
        $this->deleteJson($url.'/'.$first, [], $this->headers($a))->assertNoContent();
        $this->getJson($url.'?after_id=0', $this->headers($b))->assertJsonPath('data.items.0.deleted', true)
            ->assertJsonPath('data.items.0.body', null)->assertJsonMissingPath('data.items.0.client_message_id');
        $this->postJson($url, $payload, $this->headers($a))->assertConflict();
        $this->assertDatabaseCount('private_messages', 2);
    }

    public function test_replies_are_conversation_scoped_idempotent_and_redacted_after_deletion(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b).'/messages';
        $otherUrl = self::ROOT.'/'.$this->conversation($b, $this->adult()).'/messages';
        $parent = $this->postJson($url, $this->payload('Original'), $this->headers($a))
            ->assertCreated()->json('data.message.id');
        $payload = [...$this->payload('A reply'), 'reply_to_message_id' => $parent];
        $this->postJson($otherUrl, $payload, $this->headers($b))->assertNotFound();
        $reply = $this->postJson($url, $payload, $this->headers($b))->assertCreated()
            ->assertJsonPath('data.message.reply_to.preview', 'Original')->json('data.message.id');
        $this->postJson($url, $payload, $this->headers($b))->assertOk()->assertJsonPath('data.message.id', $reply);
        $this->postJson($url, [...$payload, 'reply_to_message_id' => null], $this->headers($b))->assertConflict();
        $this->getJson($url, $this->headers($a))->assertJsonPath('data.items.0.reply_to.id', $parent);
        $this->deleteJson($url.'/'.$parent, [], $this->headers($a))->assertNoContent();
        $this->getJson($url, $this->headers($b))->assertJsonPath('data.items.0.reply_to.type', 'unavailable')
            ->assertJsonPath('data.items.0.reply_to.preview', null);
        $this->postJson($url, [...$this->payload(), 'reply_to_message_id' => $parent], $this->headers($b))->assertNotFound();
    }

    public function test_delete_chat_clears_only_the_requesting_participants_history(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $outsider = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b);
        $messages = $url.'/messages';
        $original = $this->postJson($messages, $this->payload('Original'), $this->headers($b))
            ->assertCreated()->json('data.message.id');
        $clear = ['through_message_id' => $original];
        $this->deleteJson($url, [], $this->headers($a))->assertUnprocessable();
        $this->deleteJson($url, $clear, $this->headers($outsider))->assertNotFound();
        $this->deleteJson($url, $clear, $this->headers($a))->assertNoContent();
        $this->getJson('/api/v1/me/conversations', $this->headers($a))->assertJsonCount(0, 'data.items');
        $this->getJson($messages.'?after_id=0', $this->headers($a))->assertJsonCount(0, 'data.items');
        $this->getJson($messages, $this->headers($b))->assertJsonPath('data.items.0.body', 'Original');
        $reply = [...$this->payload('New reply'), 'reply_to_message_id' => $original];
        $this->postJson($messages, $reply, $this->headers($a))->assertNotFound();
        $this->postJson($messages, $reply, $this->headers($b))->assertCreated();
        $this->deleteJson($url, $clear, $this->headers($a))->assertNoContent();
        $this->getJson('/api/v1/me/conversations', $this->headers($a))->assertJsonCount(1, 'data.items');
        $this->getJson($messages, $this->headers($a))->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.reply_to.preview', null);
        $this->getJson($messages, $this->headers($b))->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.reply_to.preview', 'Original');
    }

    public function test_receipts_are_monotonic_and_preferences_are_per_account(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $id = $this->conversation($a, $b);
        $base = self::ROOT.'/'.$id;
        $headers = $this->headers($a);
        $first = $this->postJson($base.'/messages', $this->payload('First'), $headers)->json('data.message.id');
        $second = $this->postJson($base.'/messages', $this->payload('Second'), $headers)->json('data.message.id');
        $this->putJson($base.'/read', ['message_id' => $first], $headers)->assertNotFound();
        $headers = $this->headers($b);
        $this->getJson($base, $headers)->assertJsonPath('data.unread_count', 2)->assertJsonPath('data.receipts.last_delivered_id', null);
        $this->putJson($base.'/delivered', ['message_id' => $second], $headers)->assertJsonPath('data.last_delivered_id', $second)
            ->assertJsonPath('data.last_read_id', null);
        $this->putJson($base.'/read', ['message_id' => $second], $headers)->assertJsonPath('data.last_read_id', $second);
        $this->putJson($base.'/read', ['message_id' => $first], $headers)->assertJsonPath('data.last_read_id', $second);
        $this->putJson($base.'/delivered', ['message_id' => 999999999], $headers)->assertNotFound();
        $this->putJson($base.'/archive', ['archived' => true], $headers)->assertJsonPath('data.archived', true);
        $this->putJson($base.'/mute', ['muted' => true], $headers)->assertJsonPath('data.muted', true);
        $this->getJson('/api/v1/me/conversations', $headers)->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/me/conversations?archived=1', $headers)->assertJsonPath('data.items.0.unread_count', 0);
        $headers = $this->headers($a);
        $this->getJson($base, $headers)->assertJsonPath('data.archived', false)->assertJsonPath('data.muted', false)
            ->assertJsonPath('data.receipts.peer_read_id', $second);
        $this->postJson($base.'/messages', $this->payload(), $headers)->assertCreated();
    }

    public function test_connection_removal_and_block_revoke_content_but_keep_confidential_reporting(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $id = $this->conversation($a, $b);
        $base = self::ROOT.'/'.$id;
        $headers = $this->headers($a);
        $message = $this->postJson($base.'/messages', $this->payload(), $headers)->json('data.message.id');
        $this->deleteJson('/api/v1/users/'.$b->id.'/connection', [], $headers)->assertNoContent();
        $headers = $this->headers($b);
        $this->getJson($base.'/messages', $headers)->assertNotFound();
        $this->putJson($base.'/read', ['message_id' => $message], $headers)->assertNotFound();
        $this->getJson('/api/v1/me/conversations', $headers)->assertJsonCount(0, 'data.items');
        $report = $base.'/messages/'.$message.'/report';
        foreach (range(1, 2) as $attempt) {
            $this->postJson($report, ['reason' => 'spam'], $headers)->assertAccepted()->assertExactJson(['data' => ['received' => true]]);
        }
        $this->postJson($report, ['reason' => 'spam'], $this->headers($this->adult()))->assertAccepted();
        $this->assertDatabaseCount('private_message_reports', 1);
        $this->assertSame('active', $a->refresh()->account_status);
        $this->connect($a, $b);
        $this->getJson($base, $this->headers($b))->assertOk();
        $headers = $this->headers($a);
        $this->putJson('/api/v1/users/'.$b->id.'/block', [], $headers)->assertNoContent();
        $this->deleteJson('/api/v1/users/'.$b->id.'/block', [], $headers)->assertNoContent();
        $this->postJson($base.'/messages', $this->payload(), $headers)->assertNotFound();
        $this->assertDatabaseCount('private_messages', 1);
        $b->profile()->create(['allow_connection_requests' => true]);
        $this->putJson('/api/v1/users/'.$b->id.'/connection', [], $headers)->assertSuccessful();
        $this->getJson($base.'/messages', $headers)->assertNotFound();
        $this->postJson('/api/v1/users/'.$a->id.'/connection/accept', [], $this->headers($b))->assertNoContent();
        foreach ([$a, $b] as $participant) {
            $this->getJson($base.'/messages', $this->headers($participant))
                ->assertOk()->assertJsonPath('data.items.0.id', $message);
        }
    }

    public function test_inbox_cursor_and_channel_scope_enforce_privacy_and_eligibility(): void
    {
        config([
            'messaging.enabled' => true, 'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $a = $this->adult();
        $b = $this->adult();
        $first = $this->conversation($a, $b);
        $second = $this->conversation($a, $this->adult());
        $headers = $this->headers($a);
        $page = '/api/v1/me/conversations?per_page=1';
        $cursor = $this->getJson($page, $headers)->assertJsonPath('data.items.0.id', $second)->json('data.next_cursor');
        $this->getJson($page.'&cursor='.rawurlencode($cursor), $headers)->assertJsonPath('data.items.0.id', $first);
        $channel = 'private-messaging.users.'.$a->id;
        $this->getJson('/api/v1/me/status', $headers)->assertOk()->assertJsonMissingPath('data.messaging_channel');
        config(['messaging.realtime' => true]);
        $this->getJson('/api/v1/me/status', $headers)->assertOk()->assertJsonPath('data.messaging_channel', $channel);
        config(['messaging.realtime' => false]);
        $auth = '/api/v1/messaging/broadcasting/auth';
        $sign = ['socket_id' => '123.456', 'channel_name' => $channel];
        $hash = hash_hmac('sha256', '123.456:'.$channel, 'test-secret');
        $this->postJson($auth, $sign, $headers)->assertExactJson(['auth' => 'test-key:'.$hash]);
        $this->postJson($auth, $sign, $this->headers($b))->assertForbidden();
        $this->getJson($page.'&cursor='.rawurlencode($cursor), $this->headers($b))->assertUnprocessable();
        foreach ([
            ['account_status' => 'suspended'],
            ['age_declaration' => 'underage'],
            ['adult_eligibility_status' => 'review_required', 'age_declaration' => 'self_declared_adult'],
        ] as $attributes) {
            $b->forceFill(['account_status' => 'active', 'age_declaration' => 'unknown', 'adult_eligibility_status' => 'verified', ...$attributes])->save();
            $this->getJson(self::ROOT.'/'.$first, $this->headers($b))->assertForbidden();
            $this->getJson(self::ROOT.'/'.$first, $this->headers($a))->assertNotFound();
        }
        $event = new ConversationChanged([$a->id], 'message_persisted');
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);
        $this->assertSame([], $event->broadcastWith());
    }

    public function test_typing_is_ephemeral_and_only_reaches_an_accepted_conversation_peer(): void
    {
        config(['messaging.enabled' => true, 'messaging.realtime' => false]);
        $sender = $this->adult();
        $peer = $this->adult();
        $id = $this->conversation($sender, $peer);
        $path = self::ROOT.'/'.$id.'/typing';
        $headers = $this->headers($sender);

        Event::fake([ConversationTyping::class]);
        $this->postJson($path, [], $headers)->assertNotFound();
        config(['messaging.realtime' => true]);
        Auth::forgetGuards();
        $this->postJson($path)->assertUnauthorized();
        $this->postJson($path, [], $this->headers($this->adult()))->assertNotFound();
        $this->postJson($path, [], $this->headers($sender))->assertNoContent();
        Event::assertDispatchedOnce(ConversationTyping::class);
        Event::assertDispatched(ConversationTyping::class, fn (ConversationTyping $event): bool => $event->broadcastOn()->name === 'private-messaging.users.'.$peer->id
            && $event->broadcastWith() === ['conversation_id' => $id]);
        $this->assertDatabaseCount('private_messages', 0);
        DB::table('connections')->where('requester_id', $sender->id)->delete();
        $this->postJson($path, [], $headers)->assertNotFound();
        Event::assertDispatchedOnce(ConversationTyping::class);
    }

    public function test_database_rejects_message_sender_outside_conversation(): void
    {
        config(['messaging.enabled' => true]);
        $id = $this->conversation($this->adult(), $this->adult());
        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');
        DB::table('private_messages')->insert([
            'conversation_id' => $id, 'sender_id' => $this->adult()->id, 'type' => 'text', 'created_at' => now(), ...$this->payload(),
        ]);
    }

    private function adult(): User
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified']);
    }

    private function connect(User $a, User $b): void
    {
        DB::table('connections')->insert([
            'lower_user_id' => min($a->id, $b->id), 'higher_user_id' => max($a->id, $b->id), 'requester_id' => $a->id, 'status' => 'accepted',
        ]);
    }

    private function conversation(User $a, User $b): int
    {
        $this->connect($a, $b);

        return $this->postJson(self::ROOT, ['peer_id' => $b->id], $this->headers($a))->assertCreated()->json('data.id');
    }

    private function payload(string $text = 'Hello'): array
    {
        return ['client_message_id' => (string) Str::uuid(), 'body' => $text];
    }

    private function headers(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }
}
