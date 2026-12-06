<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Messaging\Audio\AudioValidator;
use App\Modules\Notifications\DeliverPush;
use App\Modules\Notifications\NotificationInbox;
use App\Modules\Notifications\NotificationPreferences;
use App\Modules\Notifications\NotifyPublishedGist;
use App\Modules\Notifications\PushProvider;
use App\Modules\Notifications\PushResult;
use App\Modules\SocialGraph\SocialGraph;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\IsolatedDatabaseTestCase;

final class CommunicationsTest extends IsolatedDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['messaging.enabled' => true, 'communications.voice_enabled' => true, 'communications.notifications_enabled' => true, 'communications.push_enabled' => true]);
        Storage::fake('voice_notes');
        Bus::fake([DeliverPush::class]);
    }

    public function test_voice_retry_visibility_and_private_range_playback(): void
    {
        $this->mock(AudioValidator::class)->shouldReceive('normalize')->once()->andReturn(['contents' => 'canonical audio', 'duration_ms' => 900]);
        [$sender, $peer, $conversation] = $this->conversation();
        $this->getJson($conversation, $this->headers($sender))->assertOk()
            ->assertJsonPath('data.voice.max_seconds', config('communications.voice_max_seconds'))
            ->assertJsonPath('data.voice.max_bytes', config('communications.voice_max_kib') * 1024);
        $uuid = (string) Str::uuid();
        $upload = fn (string $contents) => ['client_message_id' => $uuid, 'audio' => UploadedFile::fake()->createWithContent('misleading.txt', $contents)];
        $url = $conversation.'/messages/voice';
        $id = $this->post($url, $upload('audio source'), $this->headers($sender))->assertCreated()
            ->assertJsonPath('data.message.type', 'voice')->assertJsonPath('data.message.audio.duration_ms', 900)
            ->assertJsonStructure(['data' => ['receipts']])->json('data.message.id');
        $this->post($url, $upload('audio source'), $this->headers($sender))->assertOk()->assertJsonPath('data.message.id', $id);
        $this->post($url, $upload('different'), $this->headers($sender))->assertConflict();
        $this->assertDatabaseCount('private_messages', 1);
        $this->assertDatabaseCount('private_message_audio', 1);
        $this->assertCount(1, Storage::disk('voice_notes')->allFiles());
        $audio = $conversation.'/messages/'.$id.'/audio';
        $this->get($audio, [...$this->headers($peer), 'Range' => 'bytes=0-3'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-3/15')->assertHeader('Content-Type', 'audio/mp4');
        $this->assertStringContainsString('private', $this->get($audio, $this->headers($peer))->assertOk()->headers->get('cache-control'));
        $this->getJson($audio, $this->headers($this->adult()))->assertNotFound();
        $this->getJson($conversation.'/messages', $this->headers($peer))->assertJsonPath('data.items.0.audio.path', $audio);
        app(SocialGraph::class)->respondToConnection($peer, $sender->id, 'remove');
        $this->getJson($audio, $this->headers($peer))->assertNotFound();
        DB::table('connections')->insert(['lower_user_id' => $sender->id, 'higher_user_id' => $peer->id, 'requester_id' => $sender->id, 'status' => 'accepted']);
        config(['communications.voice_enabled' => false]);
        $this->getJson($audio, $this->headers($peer))->assertNotFound();
        $this->getJson($conversation, $this->headers($peer))->assertOk()->assertJsonPath('data.voice', null);
        $this->getJson($conversation.'/messages', $this->headers($peer))->assertJsonCount(0, 'data.items');
        config(['communications.voice_enabled' => true]);
        $this->deleteJson($conversation.'/messages/'.$id, [], $this->headers($sender))->assertNoContent();
        $this->getJson($audio, $this->headers($peer))->assertNotFound();
        $this->assertCount(1, Storage::disk('voice_notes')->allFiles());
    }

    public function test_voice_validation_limits_flags_and_revocation_during_upload(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        $url = $conversation.'/messages/voice';
        $payload = fn () => ['client_message_id' => (string) Str::uuid(), 'audio' => UploadedFile::fake()->createWithContent('test.m4a', 'invalid')];
        $this->post($url, $payload(), $this->headers($this->adult()))->assertNotFound();
        config(['communications.voice_enabled' => false]);
        $this->post($url, $payload(), $this->headers($sender))->assertNotFound();
        config(['communications.voice_enabled' => true, 'messaging.enabled' => false]);
        $this->post($url, $payload(), $this->headers($sender))->assertNotFound();
        config(['messaging.enabled' => true, 'communications.voice_max_kib' => 1, 'communications.ffprobe' => 'missing-gistkora-ffprobe']);
        $this->post($url, [...$payload(), 'audio' => UploadedFile::fake()->create('big.m4a', 2)], $this->headers($sender))->assertUnprocessable();
        $this->post($url, $payload(), $this->headers($sender))->assertStatus(503);
        $this->mock(AudioValidator::class)->shouldReceive('normalize')->once()->andReturnUsing(function () use ($sender, $peer): array {
            app(SocialGraph::class)->block($peer, $sender->id);

            return ['contents' => 'audio', 'duration_ms' => 900];
        });
        $this->post($url, $payload(), $this->headers($sender))->assertNotFound();
        $this->assertDatabaseCount('private_messages', 0);
        $this->assertDatabaseCount('private_message_audio', 0);
        $this->assertSame([], Storage::disk('voice_notes')->allFiles());
    }

    public function test_notification_capability_requires_the_flag_and_adult_access(): void
    {
        $adult = $this->adult();
        $pending = User::factory()->create(['adult_eligibility_status' => 'pending']);
        $this->getJson('/api/v1/me/eligibility', $this->headers($adult))->assertOk()
            ->assertJsonPath('data.capabilities.in_app_notifications', true)
            ->assertJsonPath('data.capabilities.background_push', true);
        $this->getJson('/api/v1/me/eligibility', $this->headers($pending))->assertOk()
            ->assertJsonPath('data.capabilities.in_app_notifications', false)
            ->assertJsonPath('data.capabilities.background_push', false);
        config(['communications.notifications_enabled' => false]);
        $this->getJson('/api/v1/me/eligibility', $this->headers($adult))->assertOk()
            ->assertJsonPath('data.capabilities.in_app_notifications', false)
            ->assertJsonPath('data.capabilities.background_push', false);
    }

    public function test_inbox_ownership_pagination_muting_and_live_authorization(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        $inbox = '/api/v1/me/notifications';
        $first = $this->sendText($conversation, $sender);
        $this->sendText($conversation, $sender);
        $this->getJson($inbox.'/unread-count', $this->headers($peer))->assertJsonPath('data.count', 2);
        $page = $this->getJson($inbox.'?per_page=1', $this->headers($peer))->assertOk()
            ->assertJsonPath('data.items.0.path', $conversation.'/messages');
        $id = $page->json('data.items.0.id');
        $cursor = $page->json('data.next_cursor');
        $this->getJson($inbox.'?cursor='.rawurlencode($cursor), $this->headers($sender))->assertUnprocessable();
        $this->getJson($inbox.'?cursor='.rawurlencode($cursor), $this->headers($peer))->assertJsonCount(1, 'data.items');
        $this->getJson($inbox.'/'.$id, $this->headers($sender))->assertNotFound();
        $this->putJson($inbox.'/'.$id.'/read', [], $this->headers($peer))->assertOk()->assertJsonPath('data.id', $id);
        $this->putJson($inbox.'/read-all', [], $this->headers($peer))->assertOk()->assertJsonPath('data.updated', 1);
        $this->getJson($inbox.'/unread-count', $this->headers($peer))->assertJsonPath('data.count', 0);
        app(NotificationInbox::class)->record($peer->id, 'private_message', $first);
        $this->assertDatabaseCount('in_app_notifications', 2);
        $this->putJson($conversation.'/mute', ['muted' => true], $this->headers($peer))->assertOk();
        $this->sendText($conversation, $sender);
        $this->assertDatabaseCount('in_app_notifications', 2);
        $this->getJson($inbox.'/'.$id, $this->headers($peer))->assertNotFound();
        $this->putJson($conversation.'/mute', ['muted' => false], $this->headers($peer))->assertOk();
        app(SocialGraph::class)->respondToConnection($sender, $peer->id, 'remove');
        $this->getJson($inbox.'/'.$id, $this->headers($peer))->assertNotFound();
    }

    public function test_published_gist_alerts_respect_relationships_and_current_visibility(): void
    {
        [$author, $connection] = $this->conversation();
        $follower = $this->adult();
        $stranger = $this->adult();
        DB::table('follows')->insert(['follower_id' => $follower->id, 'followed_id' => $author->id, 'created_at' => now()]);
        $inbox = '/api/v1/me/notifications';
        $post = fn (string $visibility) => $this->postJson('/api/v1/posts', [
            'body' => 'Test gist', 'visibility' => $visibility,
        ], $this->headers($author))->assertCreated()->json('data.id');
        foreach (['public', 'connections', 'private'] as $visibility) {
            $id = $post($visibility);
            (new NotifyPublishedGist($id))->handle(app(NotificationInbox::class));
            (new NotifyPublishedGist($id))->handle(app(NotificationInbox::class));
        }
        $this->getJson($inbox, $this->headers($connection))->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.category', 'post_published');
        $this->getJson($inbox, $this->headers($follower))->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson($inbox, $this->headers($stranger))->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($inbox, $this->headers($author))->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertDatabaseCount('in_app_notifications', 3);
        $this->putJson('/api/v1/users/'.$author->id.'/block', [], $this->headers($follower))->assertNoContent();
        $this->getJson($inbox, $this->headers($follower))->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_activity_groups_messages_without_changing_individual_notice_routing(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        $sender->profile()->updateOrCreate([], ['display_name' => 'Chat partner']);
        $first = $this->sendText($conversation, $sender);
        $this->sendText($conversation, $sender);
        $this->putJson($conversation.'/read', ['message_id' => $first], $this->headers($peer))->assertOk();

        $inbox = '/api/v1/me/notifications';
        $activity = $this->getJson($inbox.'?view=activity', $this->headers($peer))->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.actor_name', 'Chat partner')
            ->assertJsonPath('data.items.0.activity_count', 2)->assertJsonPath('data.items.0.unread_count', 1)
            ->assertJsonPath('data.items.0.path', $conversation.'/messages')
            ->assertJsonMissingPath('data.items.0.subject_id')->json('data.items.0.id');

        $this->getJson($inbox.'?view=activity&filter=games', $this->headers($peer))->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($inbox.'?view=activity&filter=invalid', $this->headers($peer))->assertUnprocessable();
        $this->getJson($inbox, $this->headers($peer))->assertOk()->assertJsonCount(2, 'data.items');
        $this->getJson($inbox.'/'.$activity, $this->headers($peer))->assertOk()
            ->assertJsonPath('data.path', $conversation.'/messages')->assertJsonMissingPath('data.actor_name');
        $this->getJson($inbox.'/'.$activity, $this->headers($sender))->assertNotFound();

        $game = $this->postJson($conversation.'/games', [
            'kind' => 'truth-or-dare', 'request_id' => (string) Str::uuid(),
        ], $this->headers($sender))->assertOk()->json('data.game.id');
        $firstPage = $this->getJson($inbox.'?view=activity&per_page=1', $this->headers($peer))->assertOk()
            ->assertJsonPath('data.items.0.activity_kind', 'game_invitation')
            ->assertJsonPath('data.items.0.game_id', $game)
            ->assertJsonPath('data.items.0.activity_count', 1);
        $cursor = rawurlencode($firstPage->json('data.next_cursor'));
        $this->getJson($inbox.'?view=activity&filter=games&cursor='.$cursor, $this->headers($peer))->assertUnprocessable();
        $this->getJson($inbox.'?view=activity&filter=games', $this->headers($peer))->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson($inbox.'?view=activity&cursor='.$cursor, $this->headers($peer))->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.activity_count', 2);
    }

    public function test_read_receipt_clears_only_notices_through_the_acknowledged_message(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        $first = $this->sendText($conversation, $sender);
        $later = $this->sendText($conversation, $sender);
        $unread = '/api/v1/me/notifications/unread-count';
        $this->putJson($conversation.'/delivered', ['message_id' => $first], $this->headers($peer))->assertOk();
        $this->getJson($unread, $this->headers($peer))->assertJsonPath('data.count', 2);
        $this->putJson($conversation.'/read', ['message_id' => $first], $this->headers($peer))->assertOk();
        $this->getJson($unread, $this->headers($peer))->assertJsonPath('data.count', 1);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $peer->id, 'subject_id' => $later, 'read_at' => null]);
        $this->putJson($conversation.'/read', ['message_id' => $first], $this->headers($peer))->assertOk();
        $this->getJson($unread, $this->headers($peer))->assertJsonPath('data.count', 1);
        $this->putJson($conversation.'/read', ['message_id' => $later], $this->headers($peer))->assertOk();
        $this->getJson($unread, $this->headers($peer))->assertJsonPath('data.count', 0);
    }

    public function test_device_rotation_transfer_logout_and_preferences(): void
    {
        $a = $this->adult();
        $b = $this->adult();
        $url = '/api/v1/me/devices';
        $aHeaders = $this->headers($a);
        $bHeaders = $this->headers($b);
        $token = str_repeat('a', 24);
        $input = ['device_id' => (string) Str::uuid(), 'platform' => 'android', 'registration_token' => $token];
        $this->postJson($url, $input)->assertUnauthorized();
        $this->postJson($url, $input, $aHeaders)->assertOk()->assertJsonMissingPath('data.registration_token');
        $this->postJson($url, $input, $aHeaders)->assertOk();
        $new = [...$input, 'registration_token' => str_repeat('b', 24)];
        $this->postJson($url, $new, $aHeaders)->assertOk();
        $other = [...$input, 'device_id' => (string) Str::uuid(), 'platform' => 'ios'];
        $this->postJson($url, $other, $aHeaders)->assertOk();
        $this->assertDatabaseCount('push_devices', 2);
        $this->assertNotSame($token, DB::table('push_devices')->where('token_hash', hash('sha256', $token))->value('encrypted_token'));
        Auth::forgetGuards();
        $this->postJson($url, $other, $bHeaders)->assertOk();
        Auth::forgetGuards();
        $this->getJson($url, $aHeaders)->assertJsonCount(1, 'data');
        $this->deleteJson($url.'/'.$other['device_id'], [], $aHeaders)->assertNoContent();
        Auth::forgetGuards();
        $this->getJson($url, $bHeaders)->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/auth/logout', [], $bHeaders)->assertNoContent();
        $this->assertDatabaseMissing('push_devices', ['user_id' => $b->id]);
        Auth::forgetGuards();
        $preferences = '/api/v1/me/notification-preferences';
        $this->getJson($preferences, $aHeaders)->assertJsonPath('data.push', false);
        $this->putJson($preferences, ['messages' => false, 'push' => true], $aHeaders)->assertOk()
            ->assertJsonPath('data.messages', false)->assertJsonPath('data.push', true);
    }

    public function test_push_deduplication_invalid_device_cleanup_and_changed_authorization(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        $settings = app(NotificationPreferences::class);
        $settings->save($peer->id, ['push' => true]);
        $registry = '/api/v1/me/devices';
        $headers = $this->headers($peer);
        $this->postJson($registry, ['device_id' => (string) Str::uuid(), 'platform' => 'ios', 'registration_token' => str_repeat('a', 24)], $headers)->assertOk();
        $this->sendText($conversation, $sender);
        $id = DB::table('in_app_notifications')->value('id');
        Bus::assertNothingDispatched();
        $provider = $this->mock(PushProvider::class);
        $provider->shouldReceive('send')->once()->with(str_repeat('a', 24), $id)->andReturn(new PushResult('sent'));
        $job = new DeliverPush($id, $peer->id);
        $job->handle(app(NotificationInbox::class), $settings, $provider);
        $job->handle(app(NotificationInbox::class), $settings, $provider);
        $this->assertDatabaseHas('push_deliveries', ['outcome' => 'sent', 'attempts' => 1]);
        $this->sendText($conversation, $sender);
        $next = DB::table('in_app_notifications')->max('id');
        $provider->shouldReceive('send')->once()->with(str_repeat('a', 24), $next)->andReturn(new PushResult('invalid_token'));
        (new DeliverPush(DB::table('in_app_notifications')->max('id'), $peer->id))->handle(app(NotificationInbox::class), $settings, $provider);
        $this->assertDatabaseCount('push_devices', 0);
        $this->postJson($registry, ['device_id' => (string) Str::uuid(), 'platform' => 'ios', 'registration_token' => str_repeat('b', 24)], $headers)->assertOk();
        $this->sendText($conversation, $sender);
        app(SocialGraph::class)->block($peer, $sender->id);
        (new DeliverPush(DB::table('in_app_notifications')->max('id'), $peer->id))->handle(app(NotificationInbox::class), $settings, $provider);
    }

    public function test_transient_delivery_is_recorded_and_retried_and_disabled_inbox_does_not_record(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        config(['communications.notifications_enabled' => false]);
        $this->sendText($conversation, $sender);
        $this->assertDatabaseCount('in_app_notifications', 0);
        $this->getJson('/api/v1/me/notifications', $this->headers($peer))->assertNotFound();
        config(['communications.notifications_enabled' => true]);
        $settings = app(NotificationPreferences::class);
        $settings->save($peer->id, ['push' => true]);
        $this->postJson('/api/v1/me/devices', ['device_id' => (string) Str::uuid(), 'platform' => 'android', 'registration_token' => str_repeat('c', 24)], $this->headers($peer))->assertOk();
        $this->sendText($conversation, $sender);
        $job = (new DeliverPush(DB::table('in_app_notifications')->value('id'), $peer->id))->withFakeQueueInteractions();
        $provider = $this->mock(PushProvider::class);
        $provider->shouldReceive('send')->twice()->andReturn(new PushResult('retry', 120), new PushResult('sent'));
        $job->handle(app(NotificationInbox::class), $settings, $provider);
        $job->assertReleased(delay: 120);
        $this->assertDatabaseHas('push_deliveries', ['outcome' => 'retry', 'attempts' => 1]);
        $job->handle(app(NotificationInbox::class), $settings, $provider);
        $this->assertDatabaseHas('push_deliveries', ['outcome' => 'sent', 'attempts' => 2]);
    }

    public function test_push_is_dispatched_only_when_the_application_transaction_commits(): void
    {
        [$sender, $peer, $conversation] = $this->conversation();
        $name = DB::connection()->getName();
        $manager = new DatabaseTransactionsManager([$name]);
        $manager->begin($name, 1);
        DB::connection()->setTransactionManager($manager);
        app(NotificationPreferences::class)->save($peer->id, ['push' => true]);

        DB::beginTransaction();
        $this->sendText($conversation, $sender);
        Bus::assertNothingDispatched();
        DB::rollBack();
        $this->assertDatabaseCount('in_app_notifications', 0);
        Bus::assertNothingDispatched();

        DB::beginTransaction();
        $this->sendText($conversation, $sender);
        Bus::assertNothingDispatched();
        DB::commit();
        Bus::assertDispatchedTimes(DeliverPush::class, 1);
    }

    public function test_connection_and_post_notices_follow_the_current_resource_state(): void
    {
        $owner = $this->adult();
        $peer = $this->adult();
        $peer->profile()->create(['allow_connection_requests' => true]);
        $graph = app(SocialGraph::class);
        $graph->requestConnection($owner, $peer->id);
        $inbox = '/api/v1/me/notifications';
        $this->getJson($inbox, $this->headers($peer))->assertOk()->assertJsonPath('data.items.0.category', 'connection_request');
        $graph->respondToConnection($peer, $owner->id, 'accept');
        $this->getJson($inbox, $this->headers($peer))->assertJsonCount(0, 'data.items');
        $this->getJson($inbox, $this->headers($owner))->assertJsonPath('data.items.0.category', 'connection_accepted');
        $post = $this->postJson('/api/v1/posts', ['body' => 'Post', 'visibility' => 'public'], $this->headers($owner))->assertCreated()->json('data.id');
        $this->postJson('/api/v1/posts/'.$post.'/comments', ['body' => 'Comment'], $this->headers($peer))->assertCreated();
        $this->getJson($inbox, $this->headers($owner))->assertJsonPath('data.items.0.path', '/api/v1/posts/'.$post.'/comments');
        $graph->block($owner, $peer->id);
        $this->getJson($inbox, $this->headers($owner))->assertJsonCount(0, 'data.items');
    }

    private function conversation(): array
    {
        $sender = $this->adult();
        $peer = $this->adult();
        DB::table('connections')->insert(['lower_user_id' => $sender->id, 'higher_user_id' => $peer->id, 'requester_id' => $sender->id, 'status' => 'accepted']);
        $id = $this->postJson('/api/v1/conversations', ['peer_id' => $peer->id], $this->headers($sender))->assertCreated()->json('data.id');

        return [$sender, $peer, '/api/v1/conversations/'.$id];
    }

    private function sendText(string $conversation, User $sender): int
    {
        return $this->postJson($conversation.'/messages', ['body' => 'private body', 'client_message_id' => (string) Str::uuid()], $this->headers($sender))
            ->assertCreated()->json('data.message.id');
    }

    private function adult(): User
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified']);
    }

    private function headers(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken, 'Accept' => 'application/json'];
    }
}
