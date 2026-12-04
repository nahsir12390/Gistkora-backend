<?php

namespace Tests\Feature;

use App\Modules\Notifications\FirebasePushProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class FirebasePushProviderTest extends TestCase
{
    public function test_http_v1_payload_and_provider_failure_classification(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gistkora-test-fcm-');
        try {
            $options = ['private_key_bits' => 2048, 'config' => base_path('tests/Fixtures/openssl.cnf')];
            $key = openssl_pkey_new($options);
            $this->assertTrue(openssl_pkey_export($key, $pem, null, $options));
            file_put_contents($file, json_encode([
                'type' => 'service_account', 'client_email' => 'fixture@example.test', 'private_key' => $pem,
            ], JSON_THROW_ON_ERROR));
            config(['communications.push_enabled' => true, 'communications.firebase_project' => 'gistkora-test', 'communications.firebase_credentials' => $file]);
            $endpoint = 'https://fcm.googleapis.com/v1/projects/gistkora-test/messages:send';
            Http::preventStrayRequests();
            Http::fake([
                'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-oauth', 'expires_in' => 3600]),
                $endpoint => Http::sequence()->push(['name' => 'fixture'])
                    ->push([], 429, ['Retry-After' => '120'])
                    ->push(['error' => ['details' => [[
                        '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED',
                    ]]]], 404)->push([], 400),
            ]);
            $provider = app(FirebasePushProvider::class);
            $this->assertSame('sent', $provider->send('fake-registration', 91)->outcome);
            $retry = $provider->send('fake-registration', 91);
            $this->assertSame('retry', $retry->outcome);
            $this->assertSame(120, $retry->retryAfter);
            $this->assertSame('invalid_token', $provider->send('fake-registration', 91)->outcome);
            $this->assertSame('permanent_failure', $provider->send('fake-registration', 91)->outcome);
            Http::assertSent(fn (Request $request): bool => $request->url() === $endpoint
                && $request->hasHeader('Authorization', 'Bearer fake-oauth')
                && $request->data() === ['message' => ['token' => 'fake-registration',
                    'notification' => ['title' => 'GistKora', 'body' => 'You have a new notification.'],
                    'android' => [
                        'priority' => 'HIGH',
                        'notification' => ['channel_id' => 'gistkora_alerts', 'sound' => 'default'],
                    ],
                    'data' => ['action' => 'open_notification', 'notice_id' => '91']]]);
            Http::assertSentCount(5);
            config(['communications.push_enabled' => false]);
            $this->assertSame('disabled', $provider->send('fake-registration', 91)->outcome);
            Http::assertSentCount(5);
        } finally {
            unlink($file);
        }
    }
}
