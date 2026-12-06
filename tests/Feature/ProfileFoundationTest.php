<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\IsolatedDatabaseTestCase;

class ProfileFoundationTest extends IsolatedDatabaseTestCase
{
    public function test_goals_are_optional_editable_and_owner_private(): void
    {
        $owner = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $viewer = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $owner->profile()->create([
            'username' => 'goals_owner', 'display_name' => 'Goals Owner',
            'visibility' => 'public', 'is_discoverable' => true,
        ]);
        $headers = $this->authenticate($owner);
        $originalOnboarding = $owner->fresh()->onboarding_status;
        $url = '/api/v1/me/profile';
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.onboarding_goals', null);
        $this->patchJson($url, ['onboarding_goals' => ['romance', 'friends']], $headers)->assertOk()
            ->assertJsonPath('data.onboarding_goals', ['romance', 'friends'])
            ->assertJsonPath('data.profile_complete', true);
        $this->assertSame($originalOnboarding, $owner->fresh()->onboarding_status);
        $this->assertDatabaseMissing('dating_profiles', ['user_id' => $owner->id]);
        $other = $this->authenticate($viewer);
        $this->getJson('/api/v1/profiles/goals_owner', $other)->assertOk()->assertJsonMissingPath('data.onboarding_goals');
        $this->getJson('/api/v1/people?search=%40goals_owner', $other)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonMissingPath('data.items.0.onboarding_goals');

        $headers = $this->authenticate($owner);
        foreach ([['invented'], ['romance', 'romance'], ['goal' => 'friends'], 'friends', null] as $invalid) {
            $this->patchJson($url, ['onboarding_goals' => $invalid], $headers)->assertUnprocessable();
        }
        $this->getJson($url, $headers)->assertJsonPath('data.onboarding_goals', ['romance', 'friends']);
        $this->patchJson($url, ['onboarding_goals' => []], $headers)->assertOk()->assertJsonPath('data.onboarding_goals', []);
        $this->patchJson($url, ['biography' => 'A profile edit'], $headers)->assertOk()->assertJsonPath('data.onboarding_goals', []);
        $this->assertDatabaseMissing('dating_profiles', ['user_id' => $owner->id]);
    }

    public function test_owner_can_complete_profile_in_steps_without_optional_fields(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $headers = $this->authenticate($owner);

        $this->getJson('/api/v1/me/profile', $headers)->assertOk()
            ->assertJsonPath('data.visibility', 'private')->assertJsonPath('data.profile_complete', false);
        $this->patchJson('/api/v1/me/profile', ['username' => 'Naija_One', 'user_id' => $other->id], $headers)
            ->assertOk()->assertJsonPath('data.username', 'naija_one')->assertJsonPath('data.profile_complete', false);
        $this->getJson('/api/v1/me/onboarding', $this->refreshAuth($headers))->assertOk()
            ->assertJsonPath('data.missing_required_fields', ['display_name']);
        $this->patchJson('/api/v1/me/profile', [
            'display_name' => 'Ada', 'adult_eligibility_status' => 'verified',
        ], $headers)->assertOk()
            ->assertJsonPath('data.profile_complete', true)->assertJsonPath('data.biography', null)
            ->assertJsonPath('data.photo', null)->assertJsonPath('data.interests', []);
        $this->getJson('/api/v1/me/onboarding', $this->refreshAuth($headers))->assertOk()
            ->assertJsonPath('data.onboarding_status', 'complete')->assertJsonPath('data.missing_required_fields', []);
        $this->getJson('/api/v1/me/eligibility', $headers)->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.can_access_adult_features', false);
        $this->getJson('/api/v1/profiles/naija_one', $headers)->assertForbidden();
        $this->assertDatabaseCount('adult_eligibility_events', 0);
        $this->assertDatabaseHas('user_profiles', ['user_id' => $owner->id, 'username' => 'naija_one']);
        $this->assertDatabaseMissing('user_profiles', ['user_id' => $other->id]);
    }

    public function test_profile_validation_and_normalized_unique_username(): void
    {
        User::factory()->create()->profile()->create(['username' => 'ada_123']);
        $owner = User::factory()->create();
        $headers = $this->authenticate($owner);
        $this->patchJson('/api/v1/me/profile', [
            'username' => 'ADA_123', 'display_name' => ' ', 'biography' => str_repeat('a', 501),
            'visibility' => 'unknown', 'show_interests' => 'yes',
        ], $headers)->assertUnprocessable()
            ->assertJsonValidationErrors(['username', 'display_name', 'biography', 'visibility', 'show_interests'], 'error.fields');
        $this->assertDatabaseMissing('user_profiles', ['user_id' => $owner->id]);
    }

    public function test_public_profiles_and_photos_enforce_visibility_and_return_only_public_fields(): void
    {
        $owner = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $viewer = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $profile = $owner->profile()->create(['username' => 'ada_123', 'display_name' => 'Ada']);
        $profile->interests()->attach(DB::table('interests')->where('slug', 'books')->value('id'));
        $viewerHeaders = $this->authenticate($viewer);
        $path = '/api/v1/profiles/ADA_123';
        $this->getJson($path, $viewerHeaders)->assertNotFound();
        $this->getJson($path.'/photo', $viewerHeaders)->assertNotFound();

        $profile->update(['visibility' => 'public']);
        $this->getJson($path, $viewerHeaders)->assertOk()->assertExactJson(['data' => [
            'user_id' => $owner->id, 'username' => 'ada_123', 'display_name' => 'Ada', 'biography' => null, 'photo' => null,
        ]]);
        $profile->update(['show_interests' => true]);
        $this->getJson($path, $viewerHeaders)->assertOk()->assertJsonPath('data.interests.0.slug', 'books');

        $owner->forceFill(['adult_eligibility_status' => 'pending'])->save();
        $this->getJson($path, $viewerHeaders)->assertNotFound();
        $owner->forceFill(['adult_eligibility_status' => 'verified', 'account_status' => 'suspended'])->save();
        $this->getJson($path, $viewerHeaders)->assertNotFound();
    }

    public function test_connection_profile_opens_a_redacted_private_page_for_visible_connections(): void
    {
        $viewer = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $peer = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $profile = $peer->profile()->create([
            'username' => 'private_peer', 'display_name' => 'Private name',
            'visibility' => 'private', 'biography' => 'Private bio',
        ]);
        $headers = $this->authenticate($viewer);
        $path = '/api/v1/me/connections/'.$peer->id.'/profile';
        $this->getJson($path, $headers)->assertNotFound();
        DB::table('connections')->insert([
            'lower_user_id' => $viewer->id, 'higher_user_id' => $peer->id,
            'requester_id' => $peer->id, 'status' => 'pending',
        ]);
        $this->getJson($path, $headers)->assertOk()->assertExactJson(['data' => ['visibility' => 'private']]);
        $this->getJson('/api/v1/profiles/private_peer/photo', $headers)->assertNotFound();
        DB::table('connections')->where('lower_user_id', $viewer->id)->update(['status' => 'accepted']);
        $this->getJson($path, $headers)->assertOk()->assertExactJson(['data' => ['visibility' => 'private']]);
        $profile->update(['visibility' => 'public']);
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.username', 'private_peer');
        $profile->update(['visibility' => 'private']);
        $this->putJson('/api/v1/users/'.$peer->id.'/block', [], $headers)->assertNoContent();
        $this->getJson($path, $headers)->assertNotFound();
    }

    public function test_people_directory_requires_opt_in_public_profile_and_excludes_blocks(): void
    {
        $this->getJson('/api/v1/people')->assertUnauthorized();
        $viewer = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $owner = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $interest = DB::table('interests')->where('slug', 'books')->value('id');
        $viewer->profile()->create()->interests()->attach($interest);
        $profile = $owner->profile()->create([
            'username' => 'campus_reader', 'display_name' => 'Amina Reader', 'biography' => 'I like reading.',
            'visibility' => 'public', 'is_discoverable' => true, 'show_interests' => true,
        ]);
        $profile->interests()->attach($interest);
        $headers = $this->authenticate($viewer);
        $this->getJson('/api/v1/people?search=Amina&shared=1', $headers)->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.username', 'campus_reader')
            ->assertJsonPath('data.items.0.biography', 'I like reading.')
            ->assertJsonCount(1, 'data.items.0.shared_interests')
            ->assertJsonPath('data.items.0.can_request_connection', true)
            ->assertJsonPath('data.items.0.connection', 'none')
            ->assertJsonMissingPath('data.items.0.email');
        $this->getJson('/api/v1/people?search=%40CAMPUS_', $headers)->assertOk()
            ->assertJsonPath('data.items.0.username', 'campus_reader');
        $this->getJson('/api/v1/people?search=reader', $headers)->assertOk()
            ->assertJsonPath('data.items.0.username', 'campus_reader');
        $this->putJson('/api/v1/users/'.$owner->id.'/connection', [], $headers)->assertSuccessful();
        $profile->update(['show_interests' => false]);
        $this->getJson('/api/v1/people', $headers)->assertOk()
            ->assertJsonCount(0, 'data.items.0.shared_interests')
            ->assertJsonPath('data.items.0.connection', 'outgoing_pending');
        $this->postJson('/api/v1/users/'.$viewer->id.'/connection/accept', [], $this->authenticate($owner))->assertNoContent();
        $this->getJson('/api/v1/people', $this->authenticate($viewer))->assertOk()->assertJsonPath('data.items.0.connection', 'connected');
        $headers = $this->authenticate($viewer);
        $profile->update(['is_discoverable' => false]);
        $this->getJson('/api/v1/people', $headers)->assertJsonCount(0, 'data.items');
        $profile->update(['is_discoverable' => true]);
        $this->putJson('/api/v1/users/'.$owner->id.'/block', [], $headers)->assertNoContent();
        $this->getJson('/api/v1/people', $headers)->assertJsonCount(0, 'data.items');
    }

    public function test_catalog_and_interest_replacement_are_scoped_to_the_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create()->profile()->create();
        $headers = $this->authenticate($owner);
        $catalog = $this->getJson('/api/v1/interests', $headers)->assertOk()->json('data');
        $first = $catalog[0]['id'];
        $second = $catalog[1]['id'];
        $other->interests()->attach($first);

        $this->putJson('/api/v1/me/interests', ['interest_ids' => [$first, $second]], $headers)
            ->assertOk()->assertJsonCount(2, 'data');
        $this->putJson('/api/v1/me/interests', ['interest_ids' => [$second]], $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->putJson('/api/v1/me/interests', ['interest_ids' => []], $headers)
            ->assertOk()->assertExactJson(['data' => []]);
        $this->assertDatabaseCount('profile_interest', 1);
        $this->assertDatabaseHas('profile_interest', ['user_profile_id' => $other->id, 'interest_id' => $first]);
    }

    public function test_duplicate_unknown_and_nonlist_interests_are_rejected(): void
    {
        $interest = DB::table('interests')->value('id');
        $headers = $this->authenticate(User::factory()->create());
        $this->putJson('/api/v1/me/interests', ['interest_ids' => [$interest, (string) $interest]], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['interest_ids.1'], 'error.fields');
        $this->putJson('/api/v1/me/interests', ['interest_ids' => [99999999]], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['interest_ids.0'], 'error.fields');
        $this->putJson('/api/v1/me/interests', ['interest_ids' => ['first' => $interest]], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['interest_ids'], 'error.fields');
        $this->assertDatabaseCount('profile_interest', 0);
    }

    public function test_unauthenticated_and_suspended_accounts_cannot_use_profile_or_eligibility_routes(): void
    {
        $this->getJson('/api/v1/me/profile')->assertUnauthorized();
        $this->getJson('/api/v1/profiles/ada_123')->assertUnauthorized();
        $this->getJson('/api/v1/interests')->assertUnauthorized();
        $this->getJson('/api/v1/me/eligibility')->assertUnauthorized();
        $headers = $this->authenticate(User::factory()->create(['account_status' => 'suspended']));
        $this->patchJson('/api/v1/me/profile', ['display_name' => 'Ada'], $headers)->assertForbidden();
        $this->getJson('/api/v1/me/eligibility', $headers)->assertForbidden();
        $this->putJson('/api/v1/me/eligibility/declaration', ['is_at_least_18' => true], $headers)->assertForbidden();
        $this->assertDatabaseCount('adult_eligibility_events', 0);
    }

    public function test_self_declarations_open_the_age_gate_without_verifying_the_account(): void
    {
        $owner = User::factory()->create();
        $headers = $this->authenticate($owner);
        $status = '/api/v1/me/eligibility';
        $this->getJson($status, $headers)->assertOk()->assertJsonPath('data.age_declaration', 'unknown')
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.minimum_age', 18);
        $this->getJson('/api/v1/profiles/ada_123', $headers)->assertForbidden();
        $version = ['policy_version' => 'age-declaration-v1'];
        $this->putJson($status.'/declaration', ['is_at_least_18' => 'true', ...$version], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['is_at_least_18'], 'error.fields');
        $this->putJson($status.'/declaration', [
            'is_at_least_18' => true, 'status' => 'verified', 'verification_status' => 'verified_adult',
            'actor_user_id' => 999999, ...$version,
        ], $headers)->assertOk()->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.age_declaration', 'self_declared_adult')
            ->assertJsonPath('data.verification_status', 'review_required')
            ->assertJsonPath('data.can_access_adult_features', true)
            ->assertJsonPath('data.capabilities.dating_discovery', false)
            ->assertJsonPath('data.capabilities.private_chat', false);
        $this->putJson($status.'/declaration', ['is_at_least_18' => true, ...$version], $headers)->assertOk();
        $this->getJson('/api/v1/profiles/ada_123', $this->refreshAuth($headers))->assertNotFound();
        $this->getJson('/api/v1/profiles/ada_123/photo', $headers)->assertNotFound();
        $this->assertDatabaseCount('adult_eligibility_events', 1);
        $this->assertDatabaseHas('adult_eligibility_events', [
            'user_id' => $owner->id, 'actor_user_id' => $owner->id, 'from_status' => 'pending', 'to_status' => 'review_required',
            'reason' => 'self_declared_adult', ...$version,
        ]);
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'adult_eligibility_status' => 'review_required']);
    }

    public function test_photo_upload_validates_content_and_enforces_access_when_normalization_is_available(): void
    {
        $owner = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $owner->profile()->create(['username' => 'ada_123', 'display_name' => 'Ada', 'visibility' => 'public']);
        $headers = $this->authenticate($owner);
        $path = '/api/v1/me/profile/photo';
        $this->post($path, ['photo' => UploadedFile::fake()->createWithContent('fake.jpg', 'not an image')], [
            ...$headers, 'Accept' => 'application/json',
        ])->assertUnprocessable()->assertJsonValidationErrors(['photo'], 'error.fields');

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
        $upload = $this->post($path, ['photo' => UploadedFile::fake()->createWithContent('photo.png', $png)], [
            ...$headers, 'Accept' => 'application/json',
        ]);
        if (! extension_loaded('gd')) {
            $upload->assertServiceUnavailable()->assertJsonPath('error.code', 'profile_photo_unavailable');
            $this->assertDatabaseCount('profile_photos', 0);

            return;
        }

        $upload->assertOk()->assertJsonPath('data.photo.mime_type', 'image/jpeg')
            ->assertJsonPath('data.photo.width', 1)->assertJsonMissingPath('data.photo.contents');
        $this->get($path, $this->refreshAuth($headers))->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $viewer = $this->authenticate(User::factory()->create(['adult_eligibility_status' => 'verified']));
        $knownPhotoPath = $this->getJson('/api/v1/profiles/ada_123', $viewer)->assertOk()->json('data.photo.path');
        $this->get($knownPhotoPath, $viewer)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->patchJson('/api/v1/me/profile', ['visibility' => 'private'], $this->refreshAuth($headers))->assertOk();
        $this->get($knownPhotoPath, $this->refreshAuth($viewer))->assertNotFound();
        Auth::forgetGuards();
        $this->getJson($knownPhotoPath)->assertUnauthorized();
        $this->get($path, $this->refreshAuth($viewer))->assertNotFound();
        $this->deleteJson($path, [], $this->refreshAuth($headers))->assertNoContent();
        $this->get($path, $headers)->assertNotFound();
    }

    public function test_database_rejects_duplicate_usernames(): void
    {
        User::factory()->create()->profile()->create(['username' => 'ada_123']);
        $other = User::factory()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        $other->profile()->create(['username' => 'ADA_123']);
    }

    public function test_database_rejects_duplicate_interest_assignments(): void
    {
        $profile = User::factory()->create()->profile()->create();
        $interest = DB::table('interests')->value('id');
        $profile->interests()->attach($interest);
        $this->expectException(UniqueConstraintViolationException::class);
        $profile->interests()->attach($interest);
    }

    public function test_database_rejects_orphan_interest_assignments(): void
    {
        $profile = User::factory()->create()->profile()->create();
        $this->expectException(QueryException::class);
        $this->expectExceptionCode(DB::connection()->getDriverName() === 'pgsql' ? '23503' : '23000');
        $profile->interests()->attach(99999999);
    }

    private function authenticate(User $user): array
    {
        return $this->refreshAuth(['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken]);
    }

    private function refreshAuth(array $headers): array
    {
        Auth::forgetGuards();

        return $headers;
    }
}
