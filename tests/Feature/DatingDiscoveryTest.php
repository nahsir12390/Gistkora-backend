<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Dating\DatingProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\IsolatedDatabaseTestCase;

class DatingDiscoveryTest extends IsolatedDatabaseTestCase
{
    private const PATH = '/api/v1/dating/discover';

    public function test_discovery_is_authenticated_and_disabled_by_default(): void
    {
        config(['dating.discovery_enabled' => false]);
        $viewer = $this->member();
        $other = $this->member();
        $this->getJson(self::PATH)->assertUnauthorized();

        $headers = $this->headers($viewer);
        $this->getJson(self::PATH, $headers)->assertNotFound();
        $this->getJson(self::PATH.'/'.$other->id, $headers)->assertNotFound();
        $this->getJson('/api/v1/me/dating/discovery-settings', $headers)->assertOk()
            ->assertJsonPath('data.eligible_for_future_discovery', true)->assertJsonPath('data.discovery_available', false);
    }

    public function test_requesters_must_be_verified_and_have_a_ready_profile(): void
    {
        $this->enableDiscovery();
        $target = $this->member();
        $notReady = [
            $this->member(['adult_eligibility_status' => 'review_required', 'age_declaration' => 'self_declared_adult']),
            $this->member(['age_declaration' => 'underage']),
            $this->member(['account_status' => 'suspended']),
            $this->member(profile: ['participation' => 'paused']),
            $this->member(profile: ['participation' => 'opted_out', 'visibility' => 'hidden']),
            $this->member(profile: ['biography' => '    ']),
            $this->member(profile: ['dating_intention_id' => null]),
        ];

        foreach ($notReady as $profile) {
            $headers = $this->headers($profile);
            $this->getJson(self::PATH, $headers)->assertForbidden();
            $this->getJson(self::PATH.'/'.$target->id, $headers)->assertForbidden();
        }
    }

    public function test_all_candidate_paths_share_eligibility_and_bidirectional_block_filters(): void
    {
        $this->enableDiscovery();
        $viewer = $this->member();
        $visible = $this->member();
        $blocked = $this->member();
        $blockedBy = $this->member();
        DB::table('user_blocks')->insert([
            ['blocker_id' => $viewer->user_id, 'blocked_id' => $blocked->user_id, 'created_at' => now()],
            ['blocker_id' => $blockedBy->user_id, 'blocked_id' => $viewer->user_id, 'created_at' => now()],
        ]);
        $hidden = [
            $viewer, $blocked, $blockedBy,
            $this->member(['account_status' => 'suspended']),
            $this->member(['age_declaration' => 'underage']),
            $this->member(['adult_eligibility_status' => 'review_required', 'age_declaration' => 'self_declared_adult']),
            $this->member(['adult_eligibility_status' => 'pending']),
            $this->member(profile: ['participation' => 'paused']),
            $this->member(profile: ['participation' => 'opted_out', 'visibility' => 'hidden']),
            $this->member(profile: ['visibility' => 'hidden']),
            $this->member(profile: ['biography' => '   ']),
            $this->member(profile: ['dating_intention_id' => null]),
        ];
        $headers = $this->headers($viewer);
        $this->getJson(self::PATH, $headers)->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $visible->id);
        foreach ($hidden as $candidate) {
            $this->getJson(self::PATH.'/'.$candidate->id, $headers)->assertNotFound();
        }

        $visible->update(['participation' => 'paused']);
        $this->getJson(self::PATH, $headers)->assertJsonCount(0, 'data.items');
        $this->getJson(self::PATH.'/'.$visible->id, $headers)->assertNotFound();
        $visible->update(['participation' => 'opted_out', 'visibility' => 'hidden']);
        $this->getJson(self::PATH, $headers)->assertJsonCount(0, 'data.items');
    }

    public function test_mutual_intentions_filter_and_shared_interests_rank_with_stable_cursor_pagination(): void
    {
        $this->enableDiscovery();
        [$one, $two] = DB::table('dating_intentions')->orderBy('id')->pluck('id')->take(2)->all();
        [$interestA, $interestB] = DB::table('interests')->orderBy('id')->pluck('id')->take(2)->all();
        $viewer = $this->member(profile: ['dating_intention_id' => $one]);
        $viewer->preferences()->create(['dating_intention_id' => $two])->interests()->attach([$interestA, $interestB]);
        $low = $this->member(profile: ['dating_intention_id' => $two]);
        $top = $this->member(profile: ['dating_intention_id' => $two]);
        $tie = $this->member(profile: ['dating_intention_id' => $two]);
        foreach ([$top, $tie] as $candidate) {
            $candidate->preferences()->create(['dating_intention_id' => $one])->interests()->attach([$interestA, $interestB]);
        }
        $conflict = $this->member(profile: ['dating_intention_id' => $two]);
        $conflict->preferences()->create(['dating_intention_id' => $two]);
        $wrongIntention = $this->member(profile: ['dating_intention_id' => $one]);
        $headers = $this->headers($viewer);
        $cursor = null;
        foreach ([$top, $tie, $low] as $candidate) {
            $url = self::PATH.'?per_page=1'.($cursor !== null ? '&cursor='.rawurlencode($cursor) : '');
            $response = $this->getJson($url, $headers)->assertOk()->assertJsonCount(1, 'data.items')
                ->assertJsonPath('data.items.0.id', $candidate->id)->assertJsonMissingPath('data.items.0.score');
            $cursor = $response->json('data.next_cursor');
        }
        $this->assertNull($cursor);
        $this->getJson(self::PATH.'/'.$conflict->id, $headers)->assertNotFound();
        $this->getJson(self::PATH.'/'.$wrongIntention->id, $headers)->assertNotFound();
        $this->getJson(self::PATH.'?cursor=tampered', $headers)->assertUnprocessable()
            ->assertJsonValidationErrors(['cursor'], 'error.fields');
    }

    public function test_ranking_weights_and_minimal_serialization(): void
    {
        $this->enableDiscovery();
        [$one, $two] = DB::table('dating_intentions')->orderBy('id')->pluck('id')->take(2)->all();
        $interest = DB::table('interests')->value('id');
        $viewer = $this->member(profile: ['dating_intention_id' => $one]);
        $viewer->preferences()->create(['location_preference' => 'Lagos', 'min_age' => 25, 'max_age' => 29])->interests()->attach($interest);
        $same = $this->member(profile: ['dating_intention_id' => $one]);
        $shared = $this->member(profile: ['dating_intention_id' => $two, 'biography' => 'Contains a private contact number']);
        $shared->preferences()->create(['location_preference' => 'Lagos'])->interests()->attach($interest);
        $shared->user->profile()->create(['display_name' => 'Private ordinary name', 'visibility' => 'private']);
        $headers = $this->headers($viewer);
        $this->getJson(self::PATH, $headers)->assertJsonPath('data.items.0.id', $same->id);
        config(['dating.weights.same_intention' => 0]);
        $this->getJson(self::PATH, $headers)->assertJsonPath('data.items.0.id', $shared->id);
        $intention = DB::table('dating_intentions')->where('id', $two)->first();
        $this->getJson(self::PATH.'/'.$shared->id, $headers)->assertOk()->assertExactJson(['data' => [
            'id' => $shared->id, 'photo_path' => null, 'display_name' => null, 'biography' => null, 'age' => 26, 'state' => 'Lagos', 'intention' => ['slug' => $intention->slug, 'name' => $intention->name],
        ]]);
    }

    public function test_candidate_lookup_and_list_share_the_discovery_rate_limit(): void
    {
        $this->enableDiscovery();
        $viewer = $this->member();
        $headers = $this->headers($viewer);
        $this->freezeSecond();
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->getJson(self::PATH.'/999999999', $headers)->assertNotFound();
        }
        $this->getJson(self::PATH, $headers)->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_demographic_preferences_exclude_incompatible_candidates(): void
    {
        $this->enableDiscovery();
        $viewer = $this->member();
        $viewer->preferences()->create(['min_age' => 25, 'max_age' => 28, 'location_preference' => 'Lagos']);
        $valid = $this->member(['dating_birth_date' => now()->subYears(28)->toDateString()]);
        $young = $this->member(['dating_birth_date' => now()->subYears(24)->toDateString()]);
        $old = $this->member(['dating_birth_date' => now()->subYears(29)->toDateString()]);
        $missing = $this->member(['dating_birth_date' => null]);
        $elsewhere = $this->member(['dating_location' => 'Abuja, FCT']);
        $reciprocal = $this->member();
        $reciprocal->preferences()->create(['min_age' => 30, 'max_age' => 40]);
        $headers = $this->headers($viewer);
        $this->getJson(self::PATH, $headers)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $valid->id);
        foreach ([$young, $old, $missing, $elsewhere, $reciprocal] as $candidate) {
            $this->getJson(self::PATH.'/'.$candidate->id, $headers)->assertNotFound();
        }
    }

    public function test_dating_photo_replacement_deletion_and_visibility(): void
    {
        $this->enableDiscovery();
        $viewer = $this->member();
        $candidate = $this->member();
        $ownerPath = '/api/v1/me/dating/photo';
        $candidatePath = self::PATH.'/'.$candidate->id.'/photo';

        $this->getJson($candidatePath, $this->headers($viewer))->assertNotFound();
        if (! extension_loaded('gd')) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
            $this->post($ownerPath, ['photo' => UploadedFile::fake()->createWithContent('dating.png', $png)],
                $this->headers($candidate))->assertServiceUnavailable();

            return;
        }

        foreach ([40, 80] as $width) {
            $this->post($ownerPath, [
                'photo' => UploadedFile::fake()->image('dating.png', $width, 40),
            ], $this->headers($candidate))->assertNoContent();

            $photo = $this->get($candidatePath, $this->headers($viewer))
                ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
            $this->assertStringContainsString('no-store', $photo->headers->get('Cache-Control'));
            $this->assertSame($width, getimagesizefromstring($photo->getContent())[0]);
        }

        $this->getJson(self::PATH.'/'.$candidate->id, $this->headers($viewer))
            ->assertJsonPath('data.photo_path', $candidatePath);
        $this->get($ownerPath, $this->headers($candidate))->assertOk();
        Auth::forgetGuards();
        $this->getJson($candidatePath)->assertUnauthorized();
        foreach (['paused', 'opted_out'] as $state) {
            $candidate->update(['participation' => $state, 'visibility' => $state === 'opted_out' ? 'hidden' : 'discoverable']);
            $this->getJson($candidatePath, $this->headers($viewer))->assertNotFound();
        }
        $candidate->update(['participation' => 'active', 'visibility' => 'discoverable']);
        $viewer->update(['participation' => 'paused']);
        $this->getJson($candidatePath, $this->headers($viewer))->assertForbidden();
        $viewer->update(['participation' => 'active']);
        $candidate->user->forceFill(['account_status' => 'suspended'])->save();
        $this->getJson($candidatePath, $this->headers($viewer))->assertNotFound();
        $candidate->user->forceFill(['account_status' => 'active'])->save();
        $viewer->user->forceFill(['adult_eligibility_status' => 'pending'])->save();
        $this->getJson($candidatePath, $this->headers($viewer))->assertForbidden();
        $viewer->user->forceFill(['adult_eligibility_status' => 'verified'])->save();
        $candidate->update(['visibility' => 'hidden']);
        $this->getJson($candidatePath, $this->headers($viewer))->assertNotFound();
        $this->get($ownerPath, $this->headers($candidate))->assertOk();
        $this->deleteJson($ownerPath, [], $this->headers($candidate))->assertNoContent();
        $this->getJson($ownerPath, $this->headers($candidate))->assertNotFound();
        $this->post($ownerPath, ['photo' => UploadedFile::fake()->image('dating.png', 40, 40)], $this->headers($candidate))->assertNoContent();
        $candidate->update(['visibility' => 'discoverable']);
        $this->get($candidatePath, $this->headers($viewer))->assertOk();
        $this->putJson(self::PATH.'/'.$candidate->id.'/block', [], $this->headers($viewer))->assertNoContent();
        $this->getJson($candidatePath, $this->headers($viewer))->assertNotFound();
        $this->deleteJson('/api/v1/me/dating/profile', [], $this->headers($candidate))->assertNoContent();
        $this->assertDatabaseMissing('dating_photos', ['dating_profile_id' => $candidate->id]);
    }

    public function test_main_profile_sources_require_current_consent_and_never_reappear_on_replacement(): void
    {
        $this->enableDiscovery();
        $viewer = $this->member();
        $candidate = $this->member();
        $main = $candidate->user->profile()->create([
            'username' => 'private_source', 'display_name' => 'Private Source',
            'biography' => 'First private biography',
        ]);
        $interest = DB::table('interests')->where('active', true)->min('id');
        $main->interests()->attach($interest);
        $main->photo()->create([
            'mime_type' => 'image/jpeg', 'width' => 1, 'height' => 1,
            'size_bytes' => 5, 'contents' => 'photo',
        ]);
        $dating = '/api/v1/me/dating/profile';
        $detail = self::PATH.'/'.$candidate->id;
        $this->getJson($detail, $this->headers($viewer))->assertOk()
            ->assertJsonPath('data.photo_path', null)->assertJsonPath('data.biography', null)
            ->assertJsonMissingPath('data.interests');

        $preview = $this->getJson($dating, $this->headers($candidate))->assertOk()->json('data.main_sources');
        $consent = ['photo_revision' => $preview['photo_revision'], 'bio_revision' => $preview['bio_revision'],
            'interests_revision' => $preview['interests_revision'], 'interest_ids' => [$interest]];
        $this->patchJson($dating, ['main_sources' => $consent], $this->headers($candidate))->assertOk();
        $card = $this->getJson($detail, $this->headers($viewer))->assertOk()
            ->assertJsonPath('data.biography', 'First private biography')
            ->assertJsonPath('data.interests.0.id', $interest)
            ->assertJsonMissingPath('data.username');
        $photo = $card->json('data.photo_path');
        $this->assertStringContainsString('?source=', $photo);
        $this->get($photo, $this->headers($viewer))->assertOk()->assertContent('photo');
        $this->getJson($detail.'/photo', $this->headers($viewer))->assertNotFound();
        $this->getJson('/api/v1/profiles/private_source/photo', $this->headers($viewer))->assertNotFound();

        $this->patchJson('/api/v1/me/profile', ['biography' => 'Replacement biography'], $this->headers($candidate))->assertOk();
        $this->deleteJson('/api/v1/me/profile/photo', [], $this->headers($candidate))->assertNoContent();
        $this->putJson('/api/v1/me/interests', ['interest_ids' => []], $this->headers($candidate))->assertOk();
        $this->putJson('/api/v1/me/interests', ['interest_ids' => [$interest]], $this->headers($candidate))->assertOk();
        $this->patchJson($dating, ['main_sources' => $consent], $this->headers($candidate))->assertConflict();
        $this->getJson($detail, $this->headers($viewer))->assertOk()
            ->assertJsonPath('data.photo_path', null)->assertJsonPath('data.biography', null)
            ->assertJsonMissingPath('data.interests');
        $this->getJson($photo, $this->headers($viewer))->assertNotFound();

        $main->photo()->create([
            'mime_type' => 'image/jpeg', 'width' => 1, 'height' => 1,
            'size_bytes' => 6, 'contents' => 'second',
        ]);
        $fresh = $this->getJson($dating, $this->headers($candidate))->assertOk()->json('data.main_sources.photo_revision');
        $this->patchJson($dating, ['main_sources' => ['photo_revision' => $fresh]], $this->headers($candidate))->assertOk();
        $newPhoto = $this->getJson($detail, $this->headers($viewer))->assertOk()->json('data.photo_path');
        $this->assertNotSame($photo, $newPhoto);
        $this->get($newPhoto, $this->headers($viewer))->assertOk()->assertContent('second');
        $this->patchJson($dating, ['main_sources' => ['photo_revision' => null]], $this->headers($candidate))->assertOk();
        $this->getJson($newPhoto, $this->headers($viewer))->assertNotFound();
    }

    public function test_candidate_safety_uses_dating_ids_and_respects_visibility(): void
    {
        $this->enableDiscovery();
        $viewer = $this->member();
        $candidate = $this->member();
        $hidden = $this->member(profile: ['visibility' => 'hidden']);
        $headers = $this->headers($viewer);
        $path = self::PATH.'/'.$candidate->id;

        $this->postJson(self::PATH.'/'.$hidden->id.'/report', ['reason' => 'spam'], $headers)->assertNotFound();
        $this->postJson($path.'/report', ['reason' => 'spam'], $headers)
            ->assertAccepted()->assertExactJson(['data' => ['received' => true]]);
        $this->assertDatabaseHas('user_reports', [
            'reporter_id' => $viewer->user_id, 'target_id' => $candidate->user_id, 'reason' => 'spam',
        ]);
        $report = DB::table('user_reports')->where('reporter_id', $viewer->user_id)->where('target_id', $candidate->user_id)->value('id');
        $this->artisan('moderation:sync')->assertSuccessful();
        $this->assertDatabaseHas('moderation_cases', ['source' => 'user_reports', 'report_id' => $report]);
        $this->putJson($path.'/block', [], $headers)->assertNoContent();
        $this->getJson($path.'/photo', $headers)->assertNotFound();
        $this->getJson($path, $headers)->assertNotFound();
        $this->assertDatabaseHas('user_blocks', ['blocker_id' => $viewer->user_id, 'blocked_id' => $candidate->user_id]);
    }

    private function enableDiscovery(): void
    {
        config(['dating.discovery_enabled' => true, 'dating.weights' => ['same_intention' => 10, 'shared_interest' => 2]]);
    }

    private function member(array $account = [], array $profile = []): DatingProfile
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified', 'dating_birth_date' => now()->subYears(26)->toDateString(), 'dating_location' => 'Ikeja, Lagos', ...$account])
            ->datingProfile()->create([
                'participation' => 'active',
                'visibility' => 'discoverable',
                'biography' => 'Dating biography',
                'dating_intention_id' => DB::table('dating_intentions')->min('id'),
                ...$profile,
            ]);
    }

    private function headers(DatingProfile $profile): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$profile->user->createToken('test')->plainTextToken];
    }
}
