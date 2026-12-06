<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Dating\DatingProfile;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\IsolatedDatabaseTestCase;

class DatingMatchingTest extends IsolatedDatabaseTestCase
{
    private const ACTION = '/api/v1/dating/interactions';

    private const OWNER = '/api/v1/me/dating';

    public function test_authentication_and_independent_off_by_default_flags(): void
    {
        config(['dating.matching_enabled' => false, 'dating.discovery_enabled' => false]);
        $actor = $this->profile();
        $target = $this->profile();
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id])->assertUnauthorized();
        $headers = $this->headers($actor);
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $headers)->assertNotFound();
        $this->getJson(self::OWNER.'/matches', $headers)->assertNotFound();
        $this->getJson(self::OWNER.'/status', $headers)
            ->assertJsonPath('data.discovery_available', false)
            ->assertJsonPath('data.matching_available', false);
        config(['dating.matching_enabled' => true]);
        $this->getJson(self::OWNER.'/status', $headers)
            ->assertJsonPath('data.discovery_available', false)
            ->assertJsonPath('data.matching_available', true);
        config(['dating.matching_enabled' => false, 'dating.discovery_enabled' => true]);
        $this->getJson(self::OWNER.'/status', $headers)
            ->assertJsonPath('data.discovery_available', true)
            ->assertJsonPath('data.matching_available', false);
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $headers)->assertNotFound();
        config(['dating.matching_enabled' => true, 'dating.discovery_enabled' => false]);
        $this->getJson('/api/v1/dating/discover', $headers)->assertNotFound();
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $headers)->assertOk();
    }

    public function test_likes_are_idempotent_mutual_matching_is_private_and_unmatch_is_terminal(): void
    {
        config(['dating.matching_enabled' => true, 'dating.discovery_enabled' => true]);
        $actor = $this->profile();
        $target = $this->profile();
        $outsider = $this->profile();
        $actorHeaders = $this->headers($actor);
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $actor->id], $actorHeaders)->assertUnprocessable();
        foreach (range(1, 2) as $attempt) {
            $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $actorHeaders)
                ->assertOk()->assertExactJson(['data' => ['status' => 'liked', 'match_id' => null]]);
        }
        $this->assertDatabaseCount('dating_interactions', 1);
        $this->getJson('/api/v1/dating/discover/'.$target->id, $actorHeaders)->assertNotFound();
        $targetHeaders = $this->headers($target);
        $this->getJson(self::OWNER.'/likes', $targetHeaders)->assertJsonCount(0, 'data.items');
        $match = $this->postJson(self::ACTION.'/like', ['candidate_id' => $actor->id], $targetHeaders)
            ->assertOk()->assertJsonPath('data.status', 'matched')->json('data.match_id');
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $actor->id], $targetHeaders)
            ->assertJsonPath('data.match_id', $match);
        $this->assertDatabaseCount('dating_matches', 1);
        $this->assertDatabaseCount('dating_interactions', 2);
        $this->assertDatabaseCount('connections', 0);
        $this->assertDatabaseCount('follows', 0);
        $this->getJson(self::OWNER.'/matches', $targetHeaders)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $match)
            ->assertJsonPath('data.items.0.candidate_id', $actor->id)
            ->assertJsonPath('data.items.0.relationship.connection', 'none')
            ->assertJsonPath('data.next_cursor', null);
        $this->getJson(self::OWNER.'/likes', $targetHeaders)->assertJsonCount(0, 'data.items');
        $this->deleteJson(self::ACTION.'/'.$actor->id, [], $targetHeaders)->assertConflict();
        $outsiderHeaders = $this->headers($outsider);
        $this->getJson(self::OWNER.'/matches?user_id='.$actor->user_id, $outsiderHeaders)->assertJsonCount(0, 'data.items');
        $this->deleteJson(self::OWNER.'/matches/'.$match, [], $outsiderHeaders)->assertNotFound();

        $targetHeaders = $this->headers($target);
        $this->deleteJson(self::OWNER.'/matches/'.$match, [], $targetHeaders)->assertNoContent();
        $this->deleteJson(self::OWNER.'/matches/'.$match, [], $targetHeaders)->assertNoContent();
        $this->assertDatabaseHas('dating_matches', ['id' => $match, 'status' => 'terminated', 'end_reason' => 'unmatched']);
        $this->assertDatabaseCount('dating_interactions', 2);
        $this->getJson('/api/v1/dating/discover/'.$actor->id, $targetHeaders)->assertNotFound();
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $actor->id], $targetHeaders)->assertNotFound();
    }

    public function test_activity_photos_require_the_current_like_or_match_and_visibility(): void
    {
        config(['dating.matching_enabled' => true, 'dating.discovery_enabled' => false]);
        $first = $this->profile();
        $second = $this->profile();
        $outsider = $this->profile();
        DB::table('dating_photos')->insert(['dating_profile_id' => $second->id, 'encoded_photo' => base64_encode('private dating photo')]);
        $likes = self::OWNER.'/likes/'.$second->id.'/photo';
        $matches = self::OWNER.'/matches/'.$second->id.'/photo';
        $this->getJson($likes, $this->headers($first))->assertNotFound();
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $second->id], $this->headers($first))->assertOk();
        $this->getJson(self::OWNER.'/likes', $this->headers($first))->assertJsonPath('data.items.0.photo_path', $likes);
        $this->get($likes, $this->headers($first))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson($likes, $this->headers($outsider))->assertNotFound();
        $this->getJson($matches, $this->headers($first))->assertNotFound();

        $match = $this->postJson(self::ACTION.'/like', ['candidate_id' => $first->id], $this->headers($second))
            ->assertOk()->json('data.match_id');
        $this->getJson($likes, $this->headers($first))->assertNotFound();
        $this->getJson(self::OWNER.'/matches', $this->headers($first))->assertJsonPath('data.items.0.photo_path', $matches);
        $this->get($matches, $this->headers($first))->assertOk();
        $second->update(['participation' => 'paused']);
        $this->getJson($matches, $this->headers($first))->assertNotFound();
        $second->update(['participation' => 'active']);
        $this->deleteJson(self::OWNER.'/matches/'.$match, [], $this->headers($first))->assertNoContent();
        $this->getJson($matches, $this->headers($first))->assertNotFound();
    }

    public function test_private_matches_can_connect_and_unmatch_after_eligibility_changes(): void
    {
        config(['dating.matching_enabled' => true]);
        $first = $this->profile();
        $second = $this->profile();
        foreach ([$first, $second] as $member) {
            $member->user->profile()->create(['display_name' => 'Private profile', 'visibility' => 'private', 'allow_connection_requests' => true]);
        }

        $this->postJson(self::ACTION.'/like', ['candidate_id' => $second->id], $this->headers($first))->assertOk();
        $match = $this->postJson(self::ACTION.'/like', ['candidate_id' => $first->id], $this->headers($second))
            ->assertOk()->json('data.match_id');
        $this->putJson('/api/v1/users/'.$second->user_id.'/connection', [], $this->headers($first))
            ->assertJsonPath('data.connection', 'outgoing_pending');
        $this->postJson('/api/v1/users/'.$first->user_id.'/connection/accept', [], $this->headers($second))
            ->assertNoContent();

        $first->user->forceFill(['adult_eligibility_status' => 'pending'])->save();
        config(['dating.matching_enabled' => false]);
        $this->getJson(self::OWNER.'/matches/manage', $this->headers($first))->assertOk()
            ->assertJsonPath('data.items.0.id', $match)
            ->assertJsonMissingPath('data.items.0.peer_user_id')
            ->assertJsonMissingPath('data.items.0.photo_path');
        $this->getJson(self::OWNER.'/matches/manage', $this->headers($this->profile()))
            ->assertOk()->assertJsonCount(0, 'data.items');
        $this->deleteJson(self::OWNER.'/matches/'.$match, [], $this->headers($first))->assertNoContent();
        $this->assertDatabaseHas('dating_matches', ['id' => $match, 'status' => 'terminated']);
        $this->assertDatabaseHas('connections', ['status' => 'accepted', 'requester_id' => $first->user_id]);
    }

    public function test_pass_expires_without_retry_extension_and_withdraw_preserves_history(): void
    {
        config(['dating.matching_enabled' => true, 'dating.discovery_enabled' => true, 'dating.pass_suppression_minutes' => 15]);
        $this->freezeSecond();
        $actor = $this->profile();
        $target = $this->profile();
        $headers = $this->headers($actor);
        $candidate = ['candidate_id' => $target->id];
        $this->postJson(self::ACTION.'/pass', $candidate, $headers)->assertNoContent();
        $this->travel(10)->minutes();
        $this->postJson(self::ACTION.'/pass', $candidate, $headers)->assertNoContent();
        $this->assertDatabaseCount('dating_interactions', 1);
        $this->getJson('/api/v1/dating/discover/'.$target->id, $headers)->assertNotFound();
        $this->postJson(self::ACTION.'/like', $candidate, $headers)->assertNotFound();
        $this->travel(5)->minutes();
        $this->getJson('/api/v1/dating/discover/'.$target->id, $headers)->assertOk();
        $this->postJson(self::ACTION.'/like', $candidate, $headers)->assertOk();
        $this->deleteJson(self::ACTION.'/'.$target->id, [], $headers)->assertNoContent();
        $this->deleteJson(self::ACTION.'/'.$target->id, [], $headers)->assertNoContent();
        $this->assertDatabaseHas('dating_interactions', ['actor_id' => $actor->user_id, 'type' => 'like', 'end_reason' => 'withdrawn']);
        $this->assertDatabaseCount('dating_interactions', 2);
        $this->getJson('/api/v1/dating/discover/'.$target->id, $headers)->assertOk();
    }

    public function test_pause_and_opt_out_hide_existing_match_and_block_permanently_ends_it(): void
    {
        config(['dating.matching_enabled' => true]);
        $actor = $this->profile();
        $peer = $this->profile();
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $peer->id], $this->headers($actor))->assertOk();
        $peerHeaders = $this->headers($peer);
        $match = $this->postJson(self::ACTION.'/like', ['candidate_id' => $actor->id], $peerHeaders)->json('data.match_id');
        $this->putJson(self::OWNER.'/pause', ['paused' => true], $peerHeaders)->assertOk();
        $actorHeaders = $this->headers($actor);
        $this->getJson(self::OWNER.'/matches', $actorHeaders)->assertJsonCount(0, 'data.items');
        $this->postJson(self::ACTION.'/like', ['candidate_id' => $peer->id], $actorHeaders)->assertNotFound();
        $peerHeaders = $this->headers($peer);
        $this->putJson(self::OWNER.'/participation', ['opted_in' => false], $peerHeaders)->assertOk();
        $this->getJson(self::OWNER.'/matches', $peerHeaders)->assertForbidden();
        $this->assertDatabaseHas('dating_matches', ['id' => $match, 'status' => 'active']);
        config(['dating.matching_enabled' => false]);
        $path = '/api/v1/users/'.$actor->user_id.'/block';
        $this->putJson($path, [], $peerHeaders)->assertNoContent();
        $this->assertDatabaseHas('dating_matches', ['id' => $match, 'status' => 'terminated', 'end_reason' => 'blocked']);
        $this->assertSame(0, DB::table('dating_interactions')->where('active_slot', 1)->count());
        $this->deleteJson($path, [], $peerHeaders)->assertNoContent();
        $this->assertDatabaseHas('dating_matches', ['id' => $match, 'status' => 'terminated']);
    }

    public function test_direct_actions_recheck_both_accounts_and_mutual_intentions(): void
    {
        config(['dating.matching_enabled' => true]);
        $viewer = $this->profile();
        $otherIntention = DB::table('dating_intentions')->max('id');
        $incompatible = $this->profile();
        $incompatible->preferences()->create(['dating_intention_id' => $otherIntention]);
        $blockedBy = $this->profile();
        DB::table('user_blocks')->insert(['blocker_id' => $blockedBy->user_id, 'blocked_id' => $viewer->user_id, 'created_at' => now()]);
        $ineligible = [
            $this->profile(['account_status' => 'suspended']),
            $this->profile(['age_declaration' => 'underage']),
            $this->profile(['age_declaration' => 'self_declared_adult', 'adult_eligibility_status' => 'review_required']),
        ];
        $headers = $this->headers($viewer);
        foreach ([...$ineligible, $incompatible, $blockedBy, $this->profile(profile: ['visibility' => 'hidden'])] as $target) {
            $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $headers)->assertNotFound();
        }
        foreach ($ineligible as $actor) {
            $this->postJson(self::ACTION.'/like', ['candidate_id' => $viewer->id], $this->headers($actor))->assertForbidden();
        }
        $this->assertDatabaseCount('dating_interactions', 0);
    }

    public function test_owner_lists_paginate_and_reject_cross_list_cursors(): void
    {
        config(['dating.matching_enabled' => true]);
        $actor = $this->profile();
        $first = $this->profile();
        $second = $this->profile();
        $headers = $this->headers($actor);
        foreach ([$first, $second] as $target) {
            $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $headers)->assertOk();
        }
        $cursor = $this->getJson(self::OWNER.'/likes?per_page=1', $headers)
            ->assertJsonPath('data.items.0.candidate_id', $second->id)->json('data.next_cursor');
        $this->getJson(self::OWNER.'/likes?per_page=1&cursor='.rawurlencode($cursor), $headers)
            ->assertJsonPath('data.items.0.candidate_id', $first->id)->assertJsonPath('data.next_cursor', null);
        $this->getJson(self::OWNER.'/matches?cursor='.rawurlencode($cursor), $headers)->assertUnprocessable();
        foreach ([$first, $second] as $target) {
            $this->postJson(self::ACTION.'/like', ['candidate_id' => $actor->id], $this->headers($target))
                ->assertJsonPath('data.status', 'matched');
        }
        $headers = $this->headers($actor);
        $cursor = $this->getJson(self::OWNER.'/matches?per_page=1', $headers)
            ->assertJsonPath('data.items.0.candidate_id', $second->id)->json('data.next_cursor');
        $this->getJson(self::OWNER.'/matches?per_page=1&cursor='.rawurlencode($cursor), $headers)
            ->assertJsonPath('data.items.0.candidate_id', $first->id)->assertJsonPath('data.next_cursor', null);
    }

    public function test_likes_and_owner_reads_share_a_rate_limit(): void
    {
        config(['dating.matching_enabled' => true]);
        $this->freezeSecond();
        $actor = $this->profile();
        $target = $this->profile();
        $headers = $this->headers($actor);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->postJson(self::ACTION.'/like', ['candidate_id' => $target->id], $headers)->assertOk();
        }
        $this->getJson(self::OWNER.'/likes', $headers)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertDatabaseCount('dating_interactions', 1);
    }

    public function test_database_rejects_duplicate_active_edges_and_malformed_pairs(): void
    {
        $a = $this->profile()->user_id;
        $b = $this->profile()->user_id;
        foreach ([
            ['dating_interactions', ['actor_id' => $a, 'target_id' => $a, 'type' => 'like']],
            ['dating_interactions', ['actor_id' => $a, 'target_id' => $b, 'type' => 'invalid']],
            ['dating_matches', ['lower_user_id' => $b, 'higher_user_id' => $a, 'matched_at' => now()]],
        ] as [$table, $row]) {
            try {
                DB::transaction(fn () => DB::table($table)->insert($row));
                $this->fail('Invalid dating record accepted.');
            } catch (QueryException $exception) {
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $this->assertSame('23514', $exception->getCode());
                } else {
                    $this->assertContains($exception->errorInfo[1], [1265, 4025]);
                }
            }
        }
        $edge = ['actor_id' => $a, 'target_id' => $b, 'type' => 'like'];
        DB::table('dating_interactions')->insert($edge);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('dating_interactions')->insert($edge);
    }

    public function test_database_rejects_duplicate_matches_for_a_canonical_pair(): void
    {
        $a = $this->profile()->user_id;
        $b = $this->profile()->user_id;
        $pair = ['lower_user_id' => $a, 'higher_user_id' => $b, 'matched_at' => now()];
        DB::table('dating_matches')->insert($pair);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('dating_matches')->insert($pair);
    }

    private function profile(array $account = [], array $profile = []): DatingProfile
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified', 'dating_birth_date' => now()->subYears(26)->toDateString(), 'dating_location' => 'Lagos', ...$account])->datingProfile()->create([
            'participation' => 'active', 'visibility' => 'discoverable', 'biography' => 'Ready',
            'dating_intention_id' => DB::table('dating_intentions')->min('id'), ...$profile,
        ]);
    }

    private function headers(DatingProfile $profile): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$profile->user->createToken('test')->plainTextToken];
    }
}
