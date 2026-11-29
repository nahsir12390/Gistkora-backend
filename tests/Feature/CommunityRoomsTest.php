<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Communities\Rooms\RoomChanged;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\IsolatedDatabaseTestCase;

class CommunityRoomsTest extends IsolatedDatabaseTestCase
{
    private const AUTH = '/api/v1/community-rooms/broadcasting/auth';

    public function test_approval_provisions_exactly_one_default_room_and_flag_defaults_off(): void
    {
        config(['community_rooms.enabled' => false]);
        $owner = $this->adult();
        $id = $this->submit($owner);
        $this->assertDatabaseCount('community_rooms', 0);
        $this->review($id, 'approve');
        $this->review($id, 'suspend');
        $this->review($id, 'restore');
        $this->assertDatabaseCount('community_rooms', 1);
        $headers = $this->headers($owner);
        $this->getJson($this->root($id), $headers)->assertNotFound();
        $this->postJson(self::AUTH, $this->subscription(1), $headers)->assertNotFound();
        config(['community_rooms.enabled' => true]);
        $this->getJson($this->root($id), $headers)->assertOk()
            ->assertJsonPath('data.0.slug', 'general')->assertJsonPath('data.0.name', 'General');
        Auth::forgetGuards();
        $this->getJson($this->root($id))->assertUnauthorized();
    }

    public function test_signed_private_channel_auth_enforces_current_membership_and_account_state(): void
    {
        config(['community_rooms.enabled' => true]);
        $this->configureSigner();
        $owner = $this->adult();
        $member = $this->adult();
        [$community, $room] = $this->approved($owner);
        $subscription = $this->subscription($room);
        $headers = $this->headers($member);
        $this->postJson(self::AUTH, $subscription, $headers)->assertForbidden();
        $this->getJson($this->root($community), $headers)->assertNotFound();
        $this->join($community, $member);
        $expected = hash_hmac('sha256', '123.456:'.$subscription['channel_name'], 'test-signing-secret');
        $this->postJson(self::AUTH, $subscription, $headers)->assertOk()->assertExactJson(['auth' => 'test-key:'.$expected]);
        $this->postJson(self::AUTH, ['socket_id' => '123.456', 'channel_name' => 'community.rooms.'.$room], $headers)->assertUnprocessable();
        $this->postJson(self::AUTH, [...$subscription, 'socket_id' => 'invalid'], $headers)->assertUnprocessable();

        $this->postJson('/api/v1/communities/'.$community.'/members/'.$member->id.'/remove', ['reason' => 'Removed'], $this->headers($owner))->assertNoContent();
        $headers = $this->headers($member);
        $this->postJson(self::AUTH, $subscription, $headers)->assertForbidden();
        $this->getJson($this->messages($community, $room), $headers)->assertNotFound();
        $this->postJson($this->messages($community, $room), $this->payload(), $headers)->assertNotFound();

        $this->review($community, 'suspend');
        $headers = $this->headers($owner);
        $this->postJson(self::AUTH, $subscription, $headers)->assertForbidden();
        $this->postJson($this->messages($community, $room), $this->payload(), $headers)->assertNotFound();
    }

    public function test_message_retries_validation_and_history_pagination(): void
    {
        config(['community_rooms.enabled' => true, 'community_rooms.message_max' => 12]);
        $owner = $this->adult();
        [$community, $room] = $this->approved($owner);
        $path = $this->messages($community, $room);
        $headers = $this->headers($owner);
        $this->postJson($path, $this->payload(' '), $headers)->assertUnprocessable();
        $this->postJson($path, $this->payload(str_repeat('x', 13)), $headers)->assertUnprocessable();
        $first = $this->payload('First');
        $one = $this->postJson($path, $first, $headers)->assertCreated()->json('data.id');
        $this->postJson($path, $first, $headers)->assertOk()->assertJsonPath('data.id', $one);
        $this->postJson($path, [...$first, 'body' => 'Different'], $headers)->assertConflict()->assertJsonPath('error.code', 'room_message_id_conflict');
        $two = $this->postJson($path, $this->payload('Second'), $headers)->assertCreated()->json('data.id');
        $three = $this->postJson($path, $this->payload('Third'), $headers)->assertCreated()->json('data.id');
        $this->assertDatabaseCount('room_messages', 3);
        $cursor = $this->getJson($path.'?per_page=1', $headers)
            ->assertJsonPath('data.items.0.id', $three)->assertJsonMissingPath('data.items.0.client_message_id')->json('data.next_cursor');
        $this->getJson($path.'?per_page=2&cursor='.rawurlencode($cursor), $headers)
            ->assertJsonPath('data.items.0.id', $two)->assertJsonPath('data.items.1.id', $one)->assertJsonPath('data.next_cursor', null);
        $this->getJson($path.'?per_page=1&after_id='.$one, $headers)
            ->assertJsonPath('data.items.0.id', $two)->assertJsonPath('data.next_after_id', $two)->assertJsonPath('data.has_more', true);
        $this->getJson($path.'?per_page=1&after_id='.$two, $headers)
            ->assertJsonPath('data.items.0.id', $three)->assertJsonPath('data.has_more', false);
        $this->getJson($path.'?cursor=invalid', $headers)->assertUnprocessable();
        $this->getJson($path.'?cursor='.rawurlencode($cursor).'&after_id='.$one, $headers)->assertUnprocessable();
        $this->deleteJson($path.'/'.$one, [], $headers)->assertNoContent();
        $this->postJson($path, $first, $headers)->assertConflict();
        $this->getJson($path, $headers)->assertJsonCount(2, 'data.items');
        $this->assertDatabaseCount('posts', 0);
        $this->assertSoftDeleted('room_messages', ['id' => $one]);
    }

    public function test_block_filter_report_deduplication_and_scoped_moderation(): void
    {
        config(['community_rooms.enabled' => true]);
        $owner = $this->adult();
        $member = $this->adult();
        $moderator = $this->adult();
        [$community, $room] = $this->approved($owner);
        $this->join($community, $member);
        $this->join($community, $moderator);
        $path = $this->messages($community, $room);
        $ownerHeaders = $this->headers($owner);
        $this->postJson('/api/v1/communities/'.$community.'/members/'.$moderator->id.'/promote', ['reason' => 'Promote'], $ownerHeaders)->assertNoContent();
        $ownerMessage = $this->postJson($path, $this->payload(), $ownerHeaders)->assertCreated()->json('data.id');
        $memberHeaders = $this->headers($member);
        $message = $this->postJson($path, $this->payload('Report me'), $memberHeaders)->assertCreated()->json('data.id');
        $this->postJson($path.'/'.$ownerMessage.'/moderate', ['reason' => 'Forbidden'], $memberHeaders)->assertForbidden();
        $headers = $this->headers($moderator);
        $this->postJson($path.'/'.$ownerMessage.'/moderate', ['reason' => 'Forbidden'], $headers)->assertForbidden();
        $this->deleteJson($path.'/'.$message, [], $headers)->assertNotFound();
        foreach (range(1, 2) as $attempt) {
            $this->postJson($path.'/'.$message.'/report', ['reason' => 'spam', 'status' => 'resolved'], $headers)->assertAccepted();
        }
        $this->assertDatabaseCount('room_message_reports', 1);
        $this->assertDatabaseHas('room_message_reports', ['message_id' => $message, 'status' => 'open']);
        $this->assertSame('active', $member->refresh()->account_status);
        $this->putJson('/api/v1/users/'.$member->id.'/block', [], $headers)->assertNoContent();
        $this->getJson($path, $headers)->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $ownerMessage);
        $this->postJson($path.'/'.$message.'/report', ['reason' => 'spam'], $headers)->assertNotFound();
        $this->postJson($path.'/'.$message.'/moderate', ['reason' => 'Policy'], $headers)->assertNoContent();
        $this->assertSoftDeleted('room_messages', ['id' => $message]);
        $this->assertDatabaseHas('community_moderation_actions', ['actor_id' => $moderator->id, 'target_user_id' => $member->id,
            'room_message_id' => $message, 'action' => 'room_message_removed']);

        [$other] = $this->approved($owner);
        $this->getJson($this->messages($other, $room), $this->headers($owner))->assertNotFound();
    }

    public function test_age_and_suspension_override_existing_membership_and_null_transport_has_no_payload(): void
    {
        config(['community_rooms.enabled' => true]);
        $this->configureSigner();
        [$community, $room] = $this->approved($this->adult());
        foreach ([
            ['age_declaration' => 'underage'],
            ['adult_eligibility_status' => 'review_required', 'age_declaration' => 'self_declared_adult'],
            ['account_status' => 'suspended'],
        ] as $attributes) {
            $user = $this->adult();
            $this->join($community, $user);
            $user->forceFill($attributes)->save();
            $headers = $this->headers($user);
            $this->postJson(self::AUTH, $this->subscription($room), $headers)->assertForbidden();
            $this->getJson($this->messages($community, $room), $headers)->assertForbidden();
            $this->postJson($this->messages($community, $room), $this->payload(), $headers)->assertForbidden();
        }
        $hint = new RoomChanged($room);
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $hint);
        $this->assertInstanceOf(PrivateChannel::class, $hint->broadcastOn()[0]);
        $this->assertSame([], $hint->broadcastWith());
        $this->assertSame('none', config('reverb.apps.apps.0.accept_client_events_from'));
        config(['community_rooms.enabled' => false]);
        $this->assertSame([], $hint->broadcastOn());
    }

    public function test_database_enforces_unique_author_retry_key(): void
    {
        $user = $this->adult();
        [, $room] = $this->approved($user);
        $row = ['room_id' => $room, 'author_id' => $user->id, ...$this->payload()];
        DB::table('room_messages')->insert($row);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('room_messages')->insert($row);
    }

    private function approved(User $owner): array
    {
        $community = $this->submit($owner);
        $this->review($community, 'approve');

        return [$community, DB::table('community_rooms')->where('community_id', $community)->value('id')];
    }

    private function submit(User $owner): int
    {
        return $this->postJson('/api/v1/communities', ['name' => 'Room fixture', 'slug' => 'room-'.Str::uuid(),
            'visibility' => 'public', 'membership_policy' => 'open'], $this->headers($owner))->assertCreated()->json('data.id');
    }

    private function review(int $community, string $decision): void
    {
        $this->artisan('communities:review', ['community' => $community, 'decision' => $decision, '--reason' => 'Test'])->assertSuccessful();
    }

    private function join(int $community, User $user): void
    {
        $this->postJson('/api/v1/communities/'.$community.'/join', [], $this->headers($user))->assertJsonPath('data.status', 'active');
    }

    private function root(int $community): string
    {
        return '/api/v1/communities/'.$community.'/rooms';
    }

    private function messages(int $community, int $room): string
    {
        return $this->root($community).'/'.$room.'/messages';
    }

    private function subscription(int $room): array
    {
        return ['socket_id' => '123.456', 'channel_name' => 'private-community.rooms.'.$room];
    }

    private function payload(string $body = 'Hello'): array
    {
        return ['client_message_id' => (string) Str::uuid(), 'body' => $body];
    }

    private function adult(): User
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified']);
    }

    private function headers(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function configureSigner(): void
    {
        config([
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-signing-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
    }
}
