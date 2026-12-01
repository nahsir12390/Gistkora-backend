<?php

namespace Tests\Feature;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\IsolatedDatabaseTestCase;

class GoogleAuthenticationTest extends IsolatedDatabaseTestCase
{
    private const GOOGLE_ENDPOINT = '/api/v1/auth/google';

    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const CLIENT_ID = 'approved.apps.googleusercontent.com';

    private const PRESENTER_ID = 'android.apps.googleusercontent.com';

    private static OpenSSLAsymmetricKey $signingKey;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_ids' => [self::CLIENT_ID],
            'services.google.presenter_client_ids' => [self::PRESENTER_ID],
        ]);
        self::$signingKey ??= openssl_pkey_new([
            'config' => base_path('tests/Fixtures/openssl.cnf'),
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $rsa = openssl_pkey_get_details(self::$signingKey)['rsa'];
        Http::preventStrayRequests();
        Http::fake([self::JWKS_URL => Http::response(['keys' => [[
            'kty' => 'RSA',
            'kid' => 'test-key',
            'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]])]);
    }

    public function test_verified_identity_provisions_an_account_and_pending_profile(): void
    {
        $token = $this->signIn([
            'id_token' => $this->googleToken(['azp' => self::PRESENTER_ID]),
            'name' => 'Spoofed',
            'adult_eligibility_status' => 'verified',
        ])
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.token_type', 'Bearer')
            ->json('data.access_token');
        $this->getJson('/api/v1/me', $this->bearer($token))
            ->assertOk()
            ->assertJsonPath('data.name', 'Google Name')
            ->assertJsonPath('data.email', 'person@example.test')
            ->assertJsonPath('data.profile.display_name', null)
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.subject');
        $this->assertDatabaseHas('authentication_identities', ['provider' => 'google', 'subject' => 'google-subject']);
        $this->assertDatabaseHas('users', ['email' => 'person@example.test', 'password' => null]);
        $this->assertDatabaseCount('user_profiles', 1);
        $this->assertNotSame($token, DB::table('personal_access_tokens')->value('token'));
    }

    public function test_unknown_cached_key_refreshes_google_keys_once(): void
    {
        $rsa = openssl_pkey_get_details(self::$signingKey)['rsa'];
        Cache::put('identity.google.jwks', ['keys' => [[
            'kty' => 'RSA',
            'kid' => 'expired-key',
            'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]], 300);

        $this->signIn();
        $this->signIn();
        Http::assertSentCount(1);
    }

    public static function invalidClaims(): array
    {
        return [
            'invalid signature' => [[]],
            'expired' => [['exp' => 1]],
            'wrong audience' => [['aud' => 'another.apps.googleusercontent.com']],
            'presenter-only audience' => [['aud' => self::PRESENTER_ID]],
            'wrong issuer' => [['iss' => 'https://example.test']],
            'missing subject' => [['sub' => null]],
            'unverified email' => [['email_verified' => false]],
            'unapproved presenter' => [['azp' => 'another.apps.googleusercontent.com']],
        ];
    }

    #[DataProvider('invalidClaims')]
    public function test_invalid_google_tokens_are_rejected(array $claims): void
    {
        $token = $this->googleToken($claims);
        if ($claims === []) {
            $parts = explode('.', $token);
            $parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';
            $token = implode('.', $parts);
        }

        $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => $token])
            ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_google_token');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_duplicate_subject_signs_in_to_the_original_account_even_if_email_changes(): void
    {
        $this->signIn();
        $this->signIn(['id_token' => $this->googleToken(['email' => 'changed@example.test'])]);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('authentication_identities', 1);
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->assertDatabaseHas('users', ['email' => 'person@example.test']);
    }

    public function test_email_collision_cannot_link_an_existing_unlinked_account(): void
    {
        User::factory()->create(['email' => 'person@example.test']);
        $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => $this->googleToken()])
            ->assertConflict()->assertJsonPath('error.code', 'account_link_required');
        $this->assertDatabaseCount('authentication_identities', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_a_second_subject_cannot_claim_an_existing_google_account(): void
    {
        $this->signIn();
        $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => $this->googleToken(['sub' => 'other-subject'])])
            ->assertConflict()->assertJsonPath('error.code', 'account_link_required');
        $this->assertDatabaseCount('authentication_identities', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_account_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->getJson('/api/v1/me/status')->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_presented_session(): void
    {
        $first = $this->signIn()->json('data.access_token');
        $other = $this->signIn()->json('data.access_token');
        $this->postJson('/api/v1/auth/logout', [], $this->bearer($first))->assertNoContent();
        $this->getJson('/api/v1/me', $this->bearer($first))->assertUnauthorized();
        $this->getJson('/api/v1/me', $this->bearer($other))->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_expired_sanctum_tokens_are_rejected(): void
    {
        $token = $this->signIn()->json('data.access_token');
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subSecond()]);
        $this->getJson('/api/v1/me', $this->bearer($token))->assertUnauthorized();
    }

    public function test_suspended_accounts_cannot_sign_in_or_use_existing_sessions(): void
    {
        $token = $this->signIn()->json('data.access_token');
        User::query()->update(['account_status' => 'suspended']);
        $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => $this->googleToken()])
            ->assertForbidden()->assertJsonPath('error.code', 'account_inactive');
        $this->getJson('/api/v1/me', $this->bearer($token))->assertForbidden();
        $this->getJson('/api/v1/me/status', $this->bearer($token))->assertForbidden();
        $this->postJson('/api/v1/auth/logout', [], $this->bearer($token))->assertNoContent();
    }

    public function test_adult_gate_denies_pending_eligibility_and_allows_verified_adults(): void
    {
        Route::get('/api/v1/test/adult', fn () => response()->noContent())
            ->middleware(['auth:sanctum', 'can:access-adult-features']);

        $token = $this->signIn()->json('data.access_token');
        $this->getJson('/api/v1/me/status', $this->bearer($token))->assertOk()->assertExactJson([
            'data' => [
                'account_status' => 'active',
                'onboarding_status' => 'pending',
                'adult_eligibility_status' => 'pending',
                'can_access_adult_features' => false,
            ],
        ]);
        $this->getJson('/api/v1/test/adult', $this->bearer($token))->assertForbidden();
        User::query()->update(['adult_eligibility_status' => 'verified']);
        $this->getJson('/api/v1/test/adult', $this->bearer($token))->assertNoContent();
    }

    public function test_invalid_request_uses_the_validation_error_envelope(): void
    {
        $this->postJson(self::GOOGLE_ENDPOINT, [])->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrors(['id_token'], 'error.fields');
        Http::assertNothingSent();
    }

    public function test_missing_google_configuration_fails_closed(): void
    {
        config(['services.google.client_ids' => []]);
        $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => $this->googleToken()])
            ->assertServiceUnavailable()->assertJsonPath('error.code', 'google_sign_in_unavailable');
        Http::assertNothingSent();
    }

    public function test_google_sign_in_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => 'invalid'])->assertUnauthorized();
        }

        $this->postJson(self::GOOGLE_ENDPOINT, ['id_token' => 'invalid'])
            ->assertTooManyRequests()->assertJsonPath('error.code', 'too_many_requests');
        Http::assertNothingSent();
    }

    private function signIn(?array $payload = null): TestResponse
    {
        return $this->postJson(self::GOOGLE_ENDPOINT, $payload ?? ['id_token' => $this->googleToken()])->assertOk();
    }

    private function bearer(string $token): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$token];
    }

    private function googleToken(array $overrides = []): string
    {
        return JWT::encode(array_replace([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT_ID,
            'exp' => now()->addHour()->timestamp,
            'sub' => 'google-subject',
            'email' => 'person@example.test',
            'email_verified' => true,
            'name' => 'Google Name',
        ], $overrides), self::$signingKey, 'RS256', 'test-key');
    }
}
