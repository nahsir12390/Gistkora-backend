<?php

namespace App\Modules\Notifications;

use Firebase\JWT\JWT;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class FirebasePushProvider implements PushProvider
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function send(#[\SensitiveParameter] string $token, int $notification): PushResult
    {
        if (! config('communications.push_enabled')) {
            return new PushResult('disabled');
        }
        $project = config('communications.firebase_project');
        $file = config('communications.firebase_credentials');
        if (! is_string($project) || ! preg_match('/\A[a-z0-9][a-z0-9-]{3,63}\z/', $project)
            || ! is_string($file) || ! is_readable($file)) {
            return new PushResult('not_configured');
        }
        $credentials = json_decode((string) @file_get_contents($file, false, null, 0, 16384), true);
        if (($credentials['type'] ?? null) !== 'service_account'
            || ! is_string($credentials['client_email'] ?? null) || ! is_string($credentials['private_key'] ?? null)) {
            return new PushResult('not_configured');
        }

        try {
            $key = 'fcm.oauth.'.hash('sha256', $project.$credentials['client_email'].$credentials['private_key']);
            $access = $this->accessToken($credentials, $key);
            if ($access instanceof PushResult) {
                return $access;
            }
            $response = $this->http()->withToken($access)->post('https://fcm.googleapis.com/v1/projects/'.$project.'/messages:send', [
                'message' => [
                    'token' => $token,
                    'notification' => ['title' => 'GistKora', 'body' => 'You have a new notification.'],
                    'android' => [
                        'priority' => 'HIGH',
                        'notification' => ['channel_id' => 'gistkora_alerts', 'sound' => 'default'],
                    ],
                    'data' => ['action' => 'open_notification', 'notice_id' => (string) $notification],
                ],
            ]);
            if ($response->successful()) {
                return new PushResult('sent');
            }
            foreach ((array) $response->json('error.details') as $detail) {
                if (($detail['@type'] ?? null) === 'type.googleapis.com/google.firebase.fcm.v1.FcmError'
                    && ($detail['errorCode'] ?? null) === 'UNREGISTERED') {
                    return new PushResult('invalid_token');
                }
            }
            if ($response->status() === 401 && $response->json('error.status') === 'UNAUTHENTICATED') {
                Cache::forget($key);

                return new PushResult('retry');
            }

            return $response->status() === 429 || $response->serverError()
                ? new PushResult('retry', $this->retryAfter($response->header('Retry-After')))
                : new PushResult('permanent_failure');
        } catch (ConnectionException) {
            return new PushResult('retry');
        } catch (\InvalidArgumentException|\DomainException|DecryptException) {
            return new PushResult('not_configured');
        }
    }

    private function accessToken(#[\SensitiveParameter] array $credentials, string $key): string|PushResult
    {
        $existing = Cache::get($key);
        if (is_string($existing)) {
            return Crypt::decryptString($existing);
        }
        $now = now()->timestamp;
        $assertion = JWT::encode([
            'iss' => $credentials['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600,
        ], $credentials['private_key'], 'RS256');
        $response = $this->http()->asForm()->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion,
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            return $response->serverError() || $response->status() === 429
                ? new PushResult('retry', $this->retryAfter($response->header('Retry-After')))
                : new PushResult('not_configured');
        }
        $seconds = (int) $response->json('expires_in') - 120;
        if ($seconds > 0) {
            Cache::put($key, Crypt::encryptString($token), min($seconds, 3480));
        }

        return $token;
    }

    private function retryAfter(string $header): int
    {
        if (ctype_digit($header)) {
            return min(3600, (int) $header);
        }

        return $header === '' ? 0 : max(0, min(3600, strtotime($header) - time()));
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(3);
    }
}
