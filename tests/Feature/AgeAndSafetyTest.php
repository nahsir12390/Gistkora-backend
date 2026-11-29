<?php

namespace Tests\Feature;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Identity\AdultEligibility;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Identity\Verification\AgeVerificationProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\IsolatedDatabaseTestCase;

class AgeAndSafetyTest extends IsolatedDatabaseTestCase
{
    private const AGE = '/api/v1/me/eligibility';

    private const DECLARATION = ['policy_version' => 'age-declaration-v1'];

    public function test_current_adult_declarations_are_consistent_in_account_and_discovery_gates(): void
    {
        $declaration = [
            'adult_eligibility_status' => 'review_required',
            'age_declaration' => 'self_declared_adult',
            'age_policy_version' => AdultEligibility::POLICY_VERSION,
            'age_declared_at' => now(),
        ];
        $allowed = User::factory()->create($declaration);
        $blocked = [
            User::factory()->create(['age_policy_version' => 'old'] + $declaration),
            User::factory()->create(['age_declared_at' => null] + $declaration),
            User::factory()->create(['adult_eligibility_status' => 'rejected'] + $declaration),
            User::factory()->create(['account_status' => 'suspended'] + $declaration),
            User::factory()->create(['age_declaration' => 'underage'] + $declaration),
        ];
        $this->assertTrue(EligibilityPolicy::canAccessAdultFeatures($allowed->refresh()));
        $this->assertNotSame('verified_adult', EligibilityPolicy::verificationStatus($allowed));
        foreach ($blocked as $user) {
            $this->assertFalse(EligibilityPolicy::canAccessAdultFeatures($user->refresh()));
        }
        $query = DB::table('users')->whereIn('id', [$allowed->id, ...array_map(fn (User $user) => $user->id, $blocked)]);
        $this->assertSame([$allowed->id], EligibilityPolicy::filterAdultAccounts($query)->pluck('id')->all());
    }

    public function test_underage_answer_cannot_be_reversed_and_preserves_safety_access(): void
    {
        $user = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $target = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $headers = $this->headers($user);
        $no = ['is_at_least_18' => false, ...self::DECLARATION];
        $this->putJson(self::AGE.'/declaration', $no, $headers)->assertOk()
            ->assertJsonPath('data.age_declaration', 'underage')->assertJsonPath('data.verification_status', 'unverified')
            ->assertJsonPath('data.capabilities.complete_profile', false)->assertJsonPath('data.capabilities.report_users', true);
        $this->putJson(self::AGE.'/declaration', $no, $headers)->assertOk();
        $this->putJson(self::AGE.'/declaration', ['is_at_least_18' => true, ...self::DECLARATION], $headers)
            ->assertConflict()->assertJsonPath('error.code', 'age_review_required');
        $this->assertDatabaseCount('adult_eligibility_events', 1);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'age_declaration' => 'underage', 'adult_eligibility_status' => 'rejected', 'age_policy_version' => 'age-declaration-v1']);
        $this->assertNotNull($user->refresh()->age_declared_at);
        Auth::forgetGuards();
        $this->getJson('/api/v1/me/profile', $headers)->assertForbidden();
        $this->getJson('/api/v1/me/dating/profile', $headers)->assertForbidden();
        $this->putJson('/api/v1/me/dating/participation', ['opted_in' => true], $headers)->assertForbidden();
        $this->putJson('/api/v1/users/'.$target->id.'/follow', [], $headers)->assertForbidden();
        $this->putJson('/api/v1/users/'.$target->id.'/block', [], $headers)->assertNoContent();
        $this->getJson('/api/v1/me/blocks', $headers)->assertOk();
        $this->postJson('/api/v1/me/reports', ['target_user_id' => $target->id, 'reason' => 'harassment'], $headers)->assertAccepted();
        $this->postJson('/api/v1/auth/logout', [], $headers)->assertNoContent();
    }

    public function test_invalid_versions_and_rate_limits_leave_eligibility_unchanged(): void
    {
        $headers = $this->headers(User::factory()->create());
        $path = self::AGE.'/declaration';
        $this->putJson($path, ['is_at_least_18' => true], $headers)->assertUnprocessable()
            ->assertJsonValidationErrors(['policy_version'], 'error.fields');
        $this->putJson($path, ['is_at_least_18' => true, 'policy_version' => 'old'], $headers)->assertConflict()
            ->assertJsonPath('error.code', 'age_policy_changed');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->putJson($path, self::DECLARATION, $headers)->assertUnprocessable();
        }
        $this->putJson($path, ['is_at_least_18' => true, ...self::DECLARATION], $headers)->assertTooManyRequests();
        $this->assertDatabaseCount('adult_eligibility_events', 0);
        $this->getJson(self::AGE, $headers)->assertJsonPath('data.age_declaration', 'unknown')
            ->assertJsonPath('data.accepted_policy_version', null);
    }

    public function test_legacy_rejection_stays_restricted_without_a_historical_declaration(): void
    {
        $headers = $this->headers(User::factory()->create(['adult_eligibility_status' => 'ineligible']));
        $this->getJson(self::AGE, $headers)->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.age_declaration', 'unknown');
        $this->putJson(self::AGE.'/declaration', ['is_at_least_18' => true, ...self::DECLARATION], $headers)->assertConflict();
    }

    public function test_reports_are_private_deduplicated_and_available_for_blocked_targets(): void
    {
        $reporter = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $target = User::factory()->create(['adult_eligibility_status' => 'verified']);
        $path = '/api/v1/me/reports';
        $payload = ['target_user_id' => $target->id, 'reason' => 'suspected_underage', 'status' => 'resolved'];
        $this->postJson($path, $payload)->assertUnauthorized();
        $headers = $this->headers($reporter);
        $peerPath = '/api/v1/users/'.$target->id;
        $this->putJson($peerPath.'/block', [], $headers)->assertNoContent();
        $this->putJson($peerPath.'/connection', [], $headers)->assertNotFound();
        $this->postJson($path, $payload, $headers)->assertAccepted()->assertExactJson(['data' => ['received' => true]]);
        $this->postJson($path, $payload, $headers)->assertAccepted();
        $this->postJson($path, ['target_user_id' => PHP_INT_MAX, 'reason' => 'suspected_underage'], $headers)
            ->assertAccepted()->assertExactJson(['data' => ['received' => true]]);
        $this->postJson($path, ['target_user_id' => $reporter->id, 'reason' => 'harassment'], $headers)->assertUnprocessable();
        $this->postJson($path, ['target_user_id' => $target->id, 'reason' => 'unknown'], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('user_reports', 1);
        $this->assertDatabaseHas('user_reports', ['reporter_id' => $reporter->id, 'target_id' => $target->id, 'status' => 'open']);
        $this->assertSame('active', $target->refresh()->account_status);
        $this->getJson($path, $this->headers($target))->assertStatus(405);
        $this->postJson($path, $payload, $this->headers(User::factory()->create(['account_status' => 'suspended'])))->assertForbidden();
    }

    public static function providerOperations(): array
    {
        return [['initiate'], ['getResult']];
    }

    #[DataProvider('providerOperations')]
    public function test_default_provider_fails_closed_without_external_calls(string $operation): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $provider = app(AgeVerificationProvider::class);
        try {
            $provider->{$operation}($operation === 'initiate' ? User::factory()->create() : 'session');
            $this->fail('The disabled provider returned a result.');
        } catch (ApiException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame('age_verification_unavailable', $exception->errorCode);
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('adult_eligibility_events', 0);
    }

    private function headers(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }
}
