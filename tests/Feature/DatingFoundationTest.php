<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Dating\DatingAccess;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\IsolatedDatabaseTestCase;

class DatingFoundationTest extends IsolatedDatabaseTestCase
{
    private const BASE = '/api/v1/me/dating';

    public function test_consent_pause_and_opt_out_control_readiness_without_erasing_drafts(): void
    {
        $user = $this->adult();
        $headers = $this->headers($user);
        $this->getJson(self::BASE.'/status', $headers)->assertOk()
            ->assertJsonPath('data.participation', 'opted_out')->assertJsonPath('data.visibility', 'hidden');
        $this->assertDatabaseCount('dating_profiles', 0);
        $intention = $this->getJson(self::BASE.'/intentions', $headers)->assertOk()->assertJsonCount(4, 'data')->json('data.0.id');
        $this->patchJson(self::BASE.'/profile', ['visibility' => 'discoverable'], $headers)->assertConflict();
        $this->putJson(self::BASE.'/participation', ['opted_in' => true], $headers)->assertOk()
            ->assertJsonPath('data.participation', 'active')->assertJsonPath('data.eligible_for_future_discovery', false);
        $this->patchJson(self::BASE.'/profile', [
            'birth_date' => now()->subYears(26)->toDateString(), 'location' => 'Ikeja, Lagos', 'visibility' => 'discoverable', 'biography' => 'A private dating bio', 'dating_intention_id' => $intention,
        ], $this->headers($user))->assertOk()->assertJsonPath('data.profile_complete', true);
        $this->getJson(self::BASE.'/status', $this->headers($user))->assertJsonPath('data.eligible_for_future_discovery', true);
        $this->putJson(self::BASE.'/pause', ['paused' => true], $headers)->assertOk()
            ->assertJsonPath('data.participation', 'paused')->assertJsonPath('data.eligible_for_future_discovery', false);
        $this->putJson(self::BASE.'/participation', ['opted_in' => true], $headers)->assertJsonPath('data.participation', 'paused');
        $this->putJson(self::BASE.'/pause', ['paused' => false], $headers)->assertJsonPath('data.eligible_for_future_discovery', true);
        $this->putJson(self::BASE.'/participation', ['opted_in' => false], $headers)->assertOk()
            ->assertJsonPath('data.visibility', 'hidden')->assertJsonPath('data.eligible_for_future_discovery', false);
        $this->putJson(self::BASE.'/participation', ['opted_in' => true], $headers)
            ->assertJsonPath('data.eligible_for_future_discovery', false);
        $this->getJson(self::BASE.'/profile', $this->headers($user))->assertJsonPath('data.biography', 'A private dating bio');
        $this->assertDatabaseCount('dating_profiles', 1);
    }

    public function test_unified_activation_requires_the_current_name_and_keeps_a_legacy_name(): void
    {
        $user = $this->adult();
        $user->profile()->create(['username' => 'one_profile', 'display_name' => 'Main Name']);
        $headers = $this->headers($user);
        $this->patchJson(self::BASE.'/profile', ['dating_display_name' => 'Legacy Name'], $headers)->assertOk();
        $this->getJson(self::BASE.'/profile', $headers)->assertOk()
            ->assertJsonPath('data.main_display_name', 'Main Name')
            ->assertJsonPath('data.use_main_display_name', false);
        $input = [
            'activate' => true, 'use_main_display_name' => true,
            'previewed_display_name' => 'Earlier Name',
            'birth_date' => now()->subYears(26)->toDateString(),
            'location' => 'Ikeja, Lagos', 'visibility' => 'discoverable',
            'dating_intention_id' => DB::table('dating_intentions')->min('id'),
        ];
        $this->patchJson(self::BASE.'/profile', $input, $headers)->assertConflict();
        $this->assertDatabaseHas('dating_profiles', ['user_id' => $user->id, 'participation' => 'opted_out', 'dating_display_name' => 'Legacy Name']);
        $input['previewed_display_name'] = 'Main Name';
        $this->patchJson(self::BASE.'/profile', $input, $headers)->assertOk()
            ->assertJsonPath('data.use_main_display_name', true)
            ->assertJsonPath('data.profile_complete', true)
            ->assertJsonPath('data.dating_display_name', 'Legacy Name');
        $this->getJson(self::BASE.'/status', $headers)->assertOk()
            ->assertJsonPath('data.eligible_for_future_discovery', true);
    }

    public function test_pending_users_can_only_prepare_private_drafts_and_suspended_users_are_denied(): void
    {
        $this->getJson(self::BASE.'/status')->assertUnauthorized();
        $pending = User::factory()->create();
        $headers = $this->headers($pending);
        $this->patchJson(self::BASE.'/profile', ['biography' => 'Draft', 'participation' => 'active'], $headers)->assertOk();
        $this->putJson(self::BASE.'/preferences', ['min_age' => 21, 'max_age' => 30], $headers)->assertOk();
        $this->putJson(self::BASE.'/participation', ['opted_in' => true], $headers)->assertForbidden();
        $this->patchJson(self::BASE.'/profile', ['visibility' => 'discoverable'], $headers)->assertForbidden();
        $this->assertDatabaseHas('dating_profiles', ['user_id' => $pending->id, 'participation' => 'opted_out', 'visibility' => 'hidden']);
        $this->getJson(self::BASE.'/status', $this->headers(User::factory()->create(['account_status' => 'suspended'])))->assertForbidden();
    }

    public function test_dating_writes_are_owner_scoped_and_ordinary_profile_reads_omit_dating_data(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $owner->profile()->create(['username' => 'ordinary', 'display_name' => 'Ordinary', 'visibility' => 'public']);
        $headers = $this->headers($owner);
        $this->patchJson(self::BASE.'/profile', ['biography' => 'Private dating data'], $headers)->assertOk();
        $this->putJson(self::BASE.'/preferences', ['location_preference' => 'Lagos'], $headers)->assertOk();
        $headers = $this->headers($viewer);
        $this->getJson('/api/v1/profiles/ordinary', $headers)->assertOk()->assertJsonPath('data.biography', null)
            ->assertJsonMissingPath('data.location_preference')->assertJsonMissingPath('data.dating_intention_id');
        $this->getJson(self::BASE.'/profile?user_id='.$owner->id, $headers)->assertJsonPath('data.biography', null);
        $this->patchJson(self::BASE.'/profile', ['user_id' => $owner->id, 'biography' => 'Viewer draft'], $headers)->assertOk();
        $this->assertDatabaseHas('dating_profiles', ['user_id' => $owner->id, 'biography' => 'Private dating data']);
        $this->assertDatabaseHas('dating_profiles', ['user_id' => $viewer->id, 'biography' => 'Viewer draft']);
        $this->getJson('/api/v1/dating/discovery', $headers)->assertNotFound();
    }

    public function test_preference_validation_replacement_and_deletion(): void
    {
        $user = $this->adult();
        $headers = $this->headers($user);
        $interest = DB::table('interests')->value('id');
        $this->putJson(self::BASE.'/preferences', ['min_age' => 17, 'max_age' => 16, 'interest_ids' => [$interest, $interest]], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['min_age', 'max_age', 'interest_ids.1'], 'error.fields');
        $this->putJson(self::BASE.'/preferences', ['min_age' => 25], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['max_age'], 'error.fields');
        $this->putJson(self::BASE.'/preferences', ['min_age' => 30, 'max_age' => 25], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['max_age'], 'error.fields');
        $this->putJson(self::BASE.'/preferences', ['min_age' => 25, 'max_age' => 37, 'interest_ids' => [$interest]], $headers)
            ->assertOk()->assertJsonPath('data.interest_ids', [$interest]);
        $this->putJson(self::BASE.'/preferences', [], $headers)->assertOk()->assertJsonPath('data.interest_ids', [])
            ->assertJsonPath('data.min_age', null);
        $this->deleteJson(self::BASE.'/profile', [], $headers)->assertNoContent();
        $this->assertDatabaseCount('dating_profiles', 0);
        $this->assertDatabaseCount('dating_preferences', 0);
    }

    public function test_future_dating_policy_observes_both_accounts_opt_out_and_blocks(): void
    {
        $one = $this->adult();
        $two = $this->adult();
        $intention = DB::table('dating_intentions')->value('id');
        foreach ([$one, $two] as $user) {
            $user->forceFill(['dating_birth_date' => now()->subYears(26)->toDateString(), 'dating_location' => 'Lagos'])->save();
            $user->datingProfile()->create([
                'participation' => 'active', 'visibility' => 'discoverable', 'biography' => 'Bio', 'dating_intention_id' => $intention,
            ]);
        }
        $policy = app(DatingAccess::class);
        $this->assertTrue($policy->allowsDiscoveryBetween($one, $two));
        $headers = $this->headers($two);
        $this->putJson('/api/v1/users/'.$one->id.'/block', [], $headers)->assertNoContent();
        $this->assertFalse($policy->allowsDiscoveryBetween($one, $two));
        $this->assertFalse($policy->allowsDiscoveryBetween($two, $one));
        $this->deleteJson('/api/v1/users/'.$one->id.'/block', [], $headers)->assertNoContent();
        $this->putJson(self::BASE.'/participation', ['opted_in' => false], $headers)->assertOk();
        $this->assertFalse($policy->allowsDiscoveryBetween($one, $two));
    }

    public function test_database_enforces_one_dating_profile_per_account(): void
    {
        $user = $this->adult();
        $user->datingProfile()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        $user->datingProfile()->create();
    }

    public function test_database_rejects_an_incomplete_age_range(): void
    {
        $profile = $this->adult()->datingProfile()->create();
        $this->expectException(QueryException::class);
        $this->expectExceptionCode(DB::connection()->getDriverName() === 'pgsql' ? '23514' : '23000');
        $profile->preferences()->create(['min_age' => 21]);
    }

    public function test_dating_demographics_validate_and_remain_owner_private(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $owner->profile()->create(['username' => 'datingowner', 'display_name' => 'Dating Owner', 'visibility' => 'public']);
        $headers = $this->headers($owner);
        $birth = now()->subYears(25)->toDateString();

        foreach ([now()->subYears(17)->toDateString(), now()->addDay()->toDateString(), 'invalid', now()->subYears(121)->toDateString()] as $invalid) {
            $this->patchJson(self::BASE.'/profile', ['birth_date' => $invalid], $headers)
                ->assertUnprocessable()->assertJsonValidationErrors(['birth_date'], 'error.fields');
        }
        $this->patchJson(self::BASE.'/profile', ['birth_date' => $birth, 'location' => 'Keffi, Nasarawa'], $headers)
            ->assertOk()->assertJsonPath('data.birth_date', $birth)->assertJsonPath('data.age', 25)
            ->assertJsonPath('data.location', 'Keffi, Nasarawa');
        $this->patchJson(self::BASE.'/profile', ['birth_date' => $birth], $headers)->assertOk();
        $this->patchJson(self::BASE.'/profile', ['birth_date' => now()->subYears(26)->toDateString()], $headers)->assertConflict();
        $this->deleteJson(self::BASE.'/profile', [], $headers)->assertNoContent();
        $this->patchJson(self::BASE.'/profile', ['birth_date' => now()->subYears(26)->toDateString()], $headers)->assertConflict();
        $this->getJson(self::BASE.'/profile', $headers)->assertOk()->assertJsonPath('data.birth_date', $birth);
        $this->assertArrayNotHasKey('dating_birth_date', $owner->refresh()->toArray());
        $this->assertArrayNotHasKey('dating_location', $owner->toArray());
        $viewerHeaders = $this->headers($viewer);
        $this->getJson('/api/v1/profiles/datingowner', $viewerHeaders)->assertOk()
            ->assertJsonMissingPath('data.birth_date')->assertJsonMissingPath('data.dating_birth_date')
            ->assertJsonMissingPath('data.dating_location');
        $this->getJson(self::BASE.'/profile?user_id='.$owner->id, $viewerHeaders)
            ->assertOk()->assertJsonPath('data.birth_date', null)->assertJsonPath('data.location', null);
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
}
