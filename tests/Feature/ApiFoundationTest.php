<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ApiFoundationTest extends TestCase
{
    public function test_health_is_public_and_returns_a_json_status(): void
    {
        $this->get('/api/v1/health', ['Accept' => 'text/html'])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['data' => ['status' => 'ok']]);
    }

    public function test_missing_and_unversioned_api_routes_return_json(): void
    {
        foreach (['/api/v1/missing', '/api/health', '/api'] as $path) {
            $this->get($path)
                ->assertNotFound()
                ->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'Not Found']]);
        }
    }

    public function test_method_errors_preserve_the_allow_header(): void
    {
        $this->post('/api/v1/health')
            ->assertStatus(405)
            ->assertHeader('Allow', 'GET, HEAD')
            ->assertJsonPath('error.code', 'method_not_allowed');
    }

    public function test_sanctum_guard_returns_json_without_a_login_redirect(): void
    {
        Route::get('/api/v1/test/protected', fn () => abort(500))->middleware('auth:sanctum');

        $this->get('/api/v1/test/protected')
            ->assertUnauthorized()
            ->assertHeaderMissing('Location')
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_forbidden_and_rate_limit_errors_preserve_status_and_retry_headers(): void
    {
        Route::get('/api/v1/test/forbidden', fn () => abort(403));
        Route::get('/api/v1/test/throttled', fn () => abort(429, '', ['Retry-After' => '60']));

        $this->get('/api/v1/test/forbidden')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->get('/api/v1/test/throttled')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '60')
            ->assertJsonPath('error.code', 'too_many_requests');
    }

    public function test_validation_returns_field_errors(): void
    {
        Route::post('/api/v1/test/validation', fn (Request $request) => $request->validate(['name' => 'required']));

        $this->post('/api/v1/test/validation')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrors(['name'], 'error.fields');
    }

    public function test_unexpected_errors_hide_exception_details_even_in_debug_mode(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/v1/test/failure', fn () => throw new RuntimeException('Internal diagnostic detail'));

        $this->get('/api/v1/test/failure')
            ->assertInternalServerError()
            ->assertExactJson(['error' => ['code' => 'internal_error', 'message' => 'Internal Server Error']]);
    }

    public function test_allowed_browser_origins_can_preflight_and_read_api_errors(): void
    {
        $origin = 'https://app.example.test';
        config(['cors.allowed_origins' => [$origin]]);

        $this->options('/api/v1/health', [], [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'GET',
            'Access-Control-Request-Headers' => 'Authorization',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', $origin)
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $this->get('/api/v1/missing', ['Origin' => $origin])
            ->assertNotFound()
            ->assertHeader('Access-Control-Allow-Origin', $origin);
    }

    public function test_unlisted_browser_origins_receive_no_cors_permission(): void
    {
        config(['cors.allowed_origins' => []]);

        $this->get('/api/v1/health', ['Origin' => 'https://unlisted.example.test'])
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        config(['cors.allowed_origins' => ['https://app.example.test']]);

        // With one configured origin, the CORS library sends that origin even on a mismatch.
        $this->get('/api/v1/health', ['Origin' => 'https://unlisted.example.test'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.test');
    }
}
