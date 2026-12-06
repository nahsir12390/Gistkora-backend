<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\IsolatedDatabaseTestCase;

class SocialGraphTest extends IsolatedDatabaseTestCase
{
    public function test_connection_introduction_is_private_immutable_and_reportable(): void
    {
        $sender = $this->member();
        $recipient = $this->member();
        $outsider = $this->member();
        $requestPath = $this->peerPath($recipient).'/connection';
        $responsePath = $this->peerPath($sender).'/connection';
        $list = '/api/v1/me/connections?status=pending';
        $note = 'I enjoyed your gist about local music.';
        $senderHeaders = $this->asMember($sender);

        $this->putJson($requestPath, ['introduction' => str_repeat('a', 241)], $senderHeaders)->assertUnprocessable();
        $this->putJson($requestPath, ['introduction' => $note], $senderHeaders)->assertOk();
        $this->putJson($requestPath, ['introduction' => 'Changed'], $senderHeaders)->assertOk();
        $requestId = $this->getJson($list, $senderHeaders)->assertJsonPath('data.items.0.introduction', $note)->json('data.items.0.request_id');
        $report = ['request_id' => $requestId, 'reason' => 'spam'];
        $this->postJson($requestPath.'/report', $report, $senderHeaders)->assertNotFound();

        $outsiderHeaders = $this->asMember($outsider);
        $this->getJson($list, $outsiderHeaders)->assertJsonPath('data.items', []);
        $this->postJson($responsePath.'/report', $report, $outsiderHeaders)->assertNotFound();
        $recipientHeaders = $this->asMember($recipient);
        $this->getJson($list, $recipientHeaders)->assertJsonPath('data.items.0.introduction', $note);
        $this->postJson($responsePath.'/report', [...$report, 'request_id' => $requestId + 1], $recipientHeaders)->assertNotFound();
        $this->postJson($responsePath.'/report', $report, $recipientHeaders)->assertNoContent();
        $this->postJson($responsePath.'/report', $report, $recipientHeaders)->assertNoContent();
        $this->assertDatabaseCount('connection_introduction_reports', 1);
        $evidence = DB::table('connection_introduction_reports')->value('evidence');
        $this->assertNotSame($note, $evidence);
        $this->assertSame($note, \Illuminate\Support\Facades\Crypt::decryptString($evidence));
        app(\App\Modules\Safety\Moderation\ReportSources::class)->import();
        $this->assertDatabaseHas('moderation_cases', ['source' => 'connection_intro_reports', 'type' => 'account']);

        $this->postJson($responsePath.'/accept', [], $recipientHeaders)->assertNoContent();
        $this->assertDatabaseHas('connections', ['id' => $requestId, 'introduction' => null]);
        $this->postJson($responsePath.'/report', $report, $recipientHeaders)->assertNotFound();
    }

    public function test_network_summary_counts_only_own_visible_relationships(): void
    {
        $actor = $this->member();
        $peer = $this->member();
        $path = '/api/v1/me/network-summary';
        $this->getJson($path)->assertUnauthorized();
        $this->putJson($this->peerPath($peer).'/follow', [], $this->asMember($actor))->assertNoContent();
        $this->putJson($this->peerPath($peer).'/connection', [], $this->asMember($actor))->assertOk();
        $this->getJson($path, $this->asMember($actor))->assertExactJson(['data' => [
            'followers' => 0, 'following' => 1, 'connections' => 0, 'incoming_requests' => 0,
        ]]);
        $this->getJson($path, $this->asMember($peer))->assertExactJson(['data' => [
            'followers' => 1, 'following' => 0, 'connections' => 0, 'incoming_requests' => 1,
        ]]);
        $this->postJson($this->peerPath($actor).'/connection/accept', [], $this->asMember($peer))->assertNoContent();
        $this->getJson($path, $this->asMember($peer))->assertJsonPath('data.connections', 1)->assertJsonPath('data.incoming_requests', 0);
        $this->putJson($this->peerPath($actor).'/block', [], $this->asMember($peer))->assertNoContent();
        $this->getJson($path, $this->asMember($peer))->assertExactJson(['data' => [
            'followers' => 0, 'following' => 0, 'connections' => 0, 'incoming_requests' => 0,
        ]]);
    }

    public function test_follow_is_idempotent_directional_and_independent_from_connections(): void
    {
        $actor = $this->member();
        $peer = $this->member();
        $path = $this->peerPath($peer);
        $headers = $this->asMember($actor);

        $this->putJson($path.'/follow', [], $headers)->assertNoContent();
        $this->putJson($path.'/follow', [], $headers)->assertNoContent();
        $this->getJson($path.'/relationship', $headers)->assertExactJson(['data' => [
            'following' => true, 'followed_by' => false, 'connection' => 'none',
            'can_follow' => true, 'can_request_connection' => true,
        ]]);
        $this->getJson('/api/v1/me/followers', $this->asMember($peer))->assertJsonPath('data.items.0.user_id', $actor->id);
        $this->assertDatabaseCount('follows', 1);
        $this->assertDatabaseCount('connections', 0);
        $headers = $this->asMember($actor);
        $this->deleteJson($path.'/follow', [], $headers)->assertNoContent();
        $this->deleteJson($path.'/follow', [], $headers)->assertNoContent();
        $this->assertDatabaseCount('follows', 0);
    }

    public function test_crossed_requests_require_explicit_acceptance_and_only_participants_can_remove(): void
    {
        $actor = $this->member();
        $peer = $this->member();
        $outsider = $this->member();
        $actorPath = $this->peerPath($actor).'/connection';
        $peerPath = $this->peerPath($peer).'/connection';
        $headers = $this->asMember($actor);
        $this->putJson($peerPath, [], $headers)->assertOk()->assertJsonPath('data.connection', 'outgoing_pending');
        $this->putJson($peerPath, [], $headers)->assertOk();
        $this->postJson($peerPath.'/accept', [], $headers)->assertNotFound();
        $this->postJson($peerPath.'/reject', [], $headers)->assertNotFound();
        $this->deleteJson($peerPath, [], $headers)->assertNotFound();
        $this->postJson($actorPath.'/accept', [], $this->asMember($outsider))->assertNotFound();

        $headers = $this->asMember($peer);
        $this->putJson($actorPath, [], $headers)->assertConflict()->assertJsonPath('error.code', 'incoming_connection_request');
        $this->postJson($actorPath.'/cancel', [], $headers)->assertNotFound();
        $this->getJson($this->peerPath($actor).'/relationship', $headers)->assertJsonPath('data.connection', 'incoming_pending');
        $this->assertDatabaseHas('connections', ['requester_id' => $actor->id, 'status' => 'pending']);
        $this->postJson($actorPath.'/accept', [], $headers)->assertNoContent();
        $this->postJson($actorPath.'/accept', [], $headers)->assertNoContent();
        $this->assertDatabaseCount('connections', 1);
        $this->getJson($this->peerPath($actor).'/relationship', $headers)->assertJsonPath('data.connection', 'connected');
        $this->deleteJson($peerPath, [], $this->asMember($actor))->assertNoContent();
        $this->assertDatabaseCount('connections', 0);
    }

    public function test_recipient_can_reject_and_sender_can_cancel_pending_requests(): void
    {
        config(['social_graph.rejection_cooldown_seconds' => 86400, 'social_graph.cancellation_cooldown_seconds' => 900]);
        $this->freezeSecond();
        $actor = $this->member();
        $peer = $this->member();
        $toPeer = $this->peerPath($peer).'/connection';
        $this->putJson($toPeer, [], $this->asMember($actor))->assertOk();
        $this->postJson($this->peerPath($actor).'/connection/reject', [], $this->asMember($peer))->assertNoContent();
        $this->assertDatabaseCount('connections', 0);
        $headers = $this->asMember($actor);
        $this->putJson($toPeer, [], $headers)->assertTooManyRequests()
            ->assertJsonPath('error.code', 'connection_request_cooldown')->assertHeader('Retry-After', '86400');
        $this->travel(25)->hours();
        $this->putJson($toPeer, [], $headers)->assertOk();
        $this->postJson($toPeer.'/cancel', [], $headers)->assertNoContent();
        $this->putJson($toPeer, [], $headers)->assertTooManyRequests()->assertHeader('Retry-After', '900');
        $this->assertDatabaseCount('connections', 0);
        $this->assertSame([
            'connection_requested', 'connection_rejected', 'connection_requested', 'connection_cancelled',
        ], DB::table('relationship_events')->orderBy('id')->pluck('event')->all());
        $this->travel(15)->minutes();
        $this->putJson($toPeer, [], $headers)->assertOk();
    }

    public function test_block_removes_edges_hides_profile_and_known_photo_and_only_own_block_can_be_removed(): void
    {
        $actor = $this->member();
        $peer = $this->member();
        $actorPath = $this->peerPath($actor);
        $peerPath = $this->peerPath($peer);
        $peerProfile = '/api/v1/profiles/'.$peer->profile->username;
        $peer->profile->photo()->create([
            'mime_type' => 'image/jpeg', 'width' => 1, 'height' => 1, 'size_bytes' => 3, 'contents' => 'img',
        ]);
        $headers = $this->asMember($actor);
        $this->putJson($peerPath.'/follow', [], $headers)->assertNoContent();
        $this->putJson($peerPath.'/connection', [], $headers)->assertOk();
        $this->get($peerProfile.'/photo', $headers)->assertOk();
        $headers = $this->asMember($peer);
        $this->putJson($actorPath.'/follow', [], $headers)->assertNoContent();
        $this->postJson($actorPath.'/connection/accept', [], $headers)->assertNoContent();
        $this->putJson($actorPath.'/block', [], $headers)->assertNoContent();
        $this->putJson($actorPath.'/block', [], $headers)->assertNoContent();
        $this->assertDatabaseCount('follows', 0);
        $this->assertDatabaseCount('connections', 0);
        $this->assertDatabaseCount('user_blocks', 1);
        $this->getJson('/api/v1/profiles/'.$actor->profile->username, $headers)->assertNotFound();
        $this->getJson('/api/v1/me/connections', $headers)->assertJsonCount(0, 'data.items');

        $headers = $this->asMember($actor);
        $this->deleteJson($peerPath.'/block', [], $headers)->assertNoContent();
        $this->putJson($peerPath.'/follow', [], $headers)->assertNotFound();
        $this->putJson($peerPath.'/connection', [], $headers)->assertNotFound();
        $this->getJson($peerPath.'/relationship', $headers)->assertNotFound();
        $this->getJson($peerProfile, $headers)->assertNotFound();
        $this->getJson($peerProfile.'/photo', $headers)->assertNotFound();

        $this->deleteJson($actorPath.'/block', [], $this->asMember($peer))->assertNoContent();
        $this->assertDatabaseCount('user_blocks', 0);
        $this->getJson($peerPath.'/relationship', $this->asMember($actor))->assertExactJson(['data' => [
            'following' => false, 'followed_by' => false, 'connection' => 'none',
            'can_follow' => true, 'can_request_connection' => true,
        ]]);
    }

    public function test_block_cancels_pending_requests_and_reciprocal_block_survives_unblock(): void
    {
        $actor = $this->member();
        $peer = $this->member();
        $actorPath = $this->peerPath($actor);
        $peerPath = $this->peerPath($peer);
        $this->putJson($peerPath.'/connection', [], $this->asMember($actor))->assertOk();
        $headers = $this->asMember($peer);
        $this->putJson($actorPath.'/block', [], $headers)->assertNoContent();
        $this->assertDatabaseCount('connections', 0);
        $this->postJson($actorPath.'/connection/accept', [], $headers)->assertNotFound();
        $this->putJson($peerPath.'/block', [], $this->asMember($actor))->assertNoContent();
        $this->deleteJson($actorPath.'/block', [], $this->asMember($peer))->assertNoContent();
        $this->assertDatabaseHas('user_blocks', ['blocker_id' => $actor->id, 'blocked_id' => $peer->id]);
        $this->putJson($actorPath.'/connection', [], $this->asMember($peer))->assertNotFound();
    }

    public function test_private_ineligible_and_suspended_targets_cannot_receive_new_edges(): void
    {
        $actor = $this->member();
        $peer = $this->member();
        $private = $this->member(visibility: 'private');
        $private->profile->update(['allow_connection_requests' => false]);
        $pending = $this->member(eligibility: 'pending');
        $suspended = $this->member(status: 'suspended');
        $headers = $this->asMember($actor);
        $this->putJson($this->peerPath($peer).'/follow', [], $headers)->assertNoContent();
        $peer->profile->update(['visibility' => 'private']);
        $this->getJson('/api/v1/profiles/'.$peer->profile->username, $headers)->assertNotFound();
        foreach ([$private, $pending, $suspended] as $unavailable) {
            $path = $this->peerPath($unavailable);
            $this->putJson($path.'/follow', [], $headers)->assertNotFound();
            $this->putJson($path.'/connection', [], $headers)->assertNotFound();
            $this->getJson($path.'/relationship', $headers)->assertNotFound();
        }
        $this->assertDatabaseCount('connections', 0);
    }

    public function test_private_accounts_can_allow_connections_with_no_profile_disclosure(): void
    {
        $actor = $this->member();
        $peer = $this->member(visibility: 'private');
        $path = $this->peerPath($peer);
        $headers = $this->asMember($actor);
        $this->putJson($path.'/follow', [], $headers)->assertNotFound();
        $this->putJson($path.'/connection', [], $headers)->assertOk()->assertJsonPath('data.connection', 'outgoing_pending');
        $this->postJson($this->peerPath($actor).'/connection/accept', [], $this->asMember($peer))->assertNoContent();
        $headers = $this->asMember($actor);
        $this->getJson($path.'/relationship', $headers)->assertJsonPath('data.connection', 'connected');
        $this->getJson('/api/v1/profiles/'.$peer->profile->username, $headers)->assertNotFound();

        $peer->profile->update(['visibility' => 'public', 'allow_follows' => false]);
        $this->putJson($path.'/follow', [], $headers)->assertNotFound();
    }

    public function test_block_list_is_cursor_paginated_and_shows_only_the_callers_blocks(): void
    {
        $actor = $this->member(eligibility: 'pending');
        $first = $this->member();
        $second = $this->member();
        $headers = $this->asMember($actor);
        $this->putJson($this->peerPath($first).'/block', [], $headers)->assertNoContent();
        $this->putJson($this->peerPath($second).'/block', [], $headers)->assertNoContent();
        $this->putJson($this->peerPath($actor).'/block', [], $this->asMember($first))->assertNoContent();

        $headers = $this->asMember($actor);
        $page = $this->getJson('/api/v1/me/blocks?per_page=1&user_id='.$first->id, $headers)
            ->assertOk()->assertJsonPath('data.items.0.user_id', $first->id);
        $this->getJson('/api/v1/me/blocks?per_page=1&cursor='.$page->json('data.next_cursor'), $headers)
            ->assertOk()->assertJsonPath('data.items.0.user_id', $second->id)->assertJsonPath('data.next_cursor', null);
        $this->deleteJson($this->peerPath($first).'/block', [], $headers)->assertNoContent();
        $this->getJson('/api/v1/me/blocks', $headers)->assertJsonCount(1, 'data.items');
        $this->assertDatabaseHas('user_blocks', ['blocker_id' => $first->id, 'blocked_id' => $actor->id]);
        $this->assertDatabaseHas('relationship_events', ['actor_id' => $actor->id, 'peer_id' => $first->id, 'event' => 'user_unblocked']);
    }

    public function test_authentication_self_checks_and_account_gates_apply_to_relationship_operations(): void
    {
        $actor = $this->member();
        $path = $this->peerPath($actor);
        $this->putJson($path.'/follow')->assertUnauthorized();
        $this->getJson('/api/v1/me/following')->assertUnauthorized();
        $headers = $this->asMember($actor);
        foreach (['follow', 'connection', 'block'] as $edge) {
            $this->putJson($path.'/'.$edge, [], $headers)->assertUnprocessable()->assertJsonValidationErrors(['user_id'], 'error.fields');
        }
        $headers = $this->asMember($this->member(eligibility: 'pending'));
        $this->putJson($path.'/follow', [], $headers)->assertForbidden();
        $this->putJson($path.'/connection', [], $headers)->assertForbidden();
        $this->getJson('/api/v1/me/connections', $headers)->assertForbidden();
        $this->putJson($path.'/block', [], $headers)->assertNoContent();
        $this->deleteJson($path.'/block', [], $headers)->assertNoContent();
        $headers = $this->asMember($this->member(status: 'suspended'));
        $this->putJson($path.'/follow', [], $headers)->assertForbidden();
        $this->putJson($path.'/block', [], $headers)->assertForbidden();
    }

    public function test_owner_lists_are_cursor_paginated_and_exclude_ineligible_peers(): void
    {
        $actor = $this->member();
        $peers = [$this->member(), $this->member(), $this->member()];
        $headers = $this->asMember($actor);
        foreach ($peers as $peer) {
            $this->putJson($this->peerPath($peer).'/follow', [], $headers)->assertNoContent();
            $this->putJson($this->peerPath($peer).'/connection', [], $headers)->assertOk();
        }
        $peers[2]->forceFill(['adult_eligibility_status' => 'pending'])->save();

        foreach (['/api/v1/me/following?per_page=1', '/api/v1/me/connections?status=pending&per_page=1'] as $url) {
            $first = $this->getJson($url, $headers)->assertOk()->assertJsonCount(1, 'data.items');
            $second = $this->getJson($url.'&cursor='.rawurlencode($first->json('data.next_cursor')), $headers)
                ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.next_cursor', null);
            $this->assertEqualsCanonicalizing([$peers[0]->id, $peers[1]->id], [
                $first->json('data.items.0.user_id'), $second->json('data.items.0.user_id'),
            ]);
            $this->getJson($url.'&cursor='.rawurlencode($second->json('data.previous_cursor')), $headers)
                ->assertOk()->assertJsonPath('data.items.0.user_id', $first->json('data.items.0.user_id'));
        }
        $this->getJson('/api/v1/me/following?per_page=51', $headers)->assertUnprocessable();
        $this->getJson('/api/v1/me/following?cursor='.rawurlencode(base64_encode('{}')), $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['cursor'], 'error.fields');
    }

    public function test_database_rejects_a_second_connection_for_the_same_pair(): void
    {
        $first = $this->member();
        $second = $this->member();
        $pair = ['lower_user_id' => $first->id, 'higher_user_id' => $second->id];
        DB::table('connections')->insert([...$pair, 'requester_id' => $first->id]);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('connections')->insert([...$pair, 'requester_id' => $second->id]);
    }

    public function test_database_rejects_unordered_pairs_and_self_edges(): void
    {
        $first = $this->member();
        $second = $this->member();
        foreach ([
            'follows' => ['follower_id' => $first->id, 'followed_id' => $first->id, 'created_at' => now()],
            'user_blocks' => ['blocker_id' => $first->id, 'blocked_id' => $first->id, 'created_at' => now()],
            'connections' => ['lower_user_id' => $second->id, 'higher_user_id' => $first->id, 'requester_id' => $first->id],
        ] as $table => $row) {
            try {
                DB::table($table)->insert($row);
                $this->fail("Invalid edge was accepted by {$table}.");
            } catch (QueryException $exception) {
                $this->assertSame(4025, $exception->errorInfo[1]);
            }
        }
    }

    private function member(string $eligibility = 'verified', string $status = 'active', string $visibility = 'public'): User
    {
        $user = User::factory()->create(['account_status' => $status, 'adult_eligibility_status' => $eligibility]);
        $user->profile()->create(['username' => 'member_'.$user->id, 'display_name' => 'Member', 'visibility' => $visibility]);

        return $user;
    }

    private function asMember(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function peerPath(User $user): string
    {
        return '/api/v1/users/'.$user->id;
    }
}
