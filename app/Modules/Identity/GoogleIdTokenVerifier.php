<?php

namespace App\Modules\Identity;

use App\Http\Responses\ApiException;
use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use stdClass;
use TypeError;
use UnexpectedValueException;

final class GoogleIdTokenVerifier implements GoogleTokenVerifier
{
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    public function verify(#[\SensitiveParameter] string $token): VerifiedGoogleIdentity
    {
        $clientIds = config('services.google.client_ids');
        if ($clientIds === []) {
            throw $this->unavailable();
        }

        if (! preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/', $token)) {
            throw $this->invalidToken();
        }

        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $token, 2)[0]));
        } catch (InvalidArgumentException|UnexpectedValueException|DomainException|TypeError) {
            throw $this->invalidToken();
        }

        $keyId = $header->kid ?? null;
        if (($header->alg ?? null) !== 'RS256' || ! is_string($keyId) || $keyId === '' || strlen($keyId) > 128) {
            throw $this->invalidToken();
        }

        try {
            $wasCached = Cache::has('identity.google.jwks');
            $keys = JWK::parseKeySet($this->jwks(), 'RS256');
            if (! isset($keys[$keyId]) && $wasCached && Cache::add('identity.google.jwks.refresh', true, 60)) {
                $keys = JWK::parseKeySet($this->jwks(refresh: true), 'RS256');
            }
        } catch (InvalidArgumentException|UnexpectedValueException|DomainException|TypeError) {
            Cache::forget('identity.google.jwks');
            throw $this->unavailable();
        }

        try {
            $headers = new stdClass;
            $claims = JWT::decode($token, $keys, $headers);
        } catch (InvalidArgumentException|UnexpectedValueException|DomainException|TypeError) {
            throw $this->invalidToken();
        }

        $presenterIds = [...$clientIds, ...config('services.google.presenter_client_ids')];

        if (($headers->alg ?? null) !== 'RS256'
            || ! in_array($claims->iss ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
            || ! in_array($claims->aud ?? null, $clientIds, true)
            || (property_exists($claims, 'azp') && ! in_array($claims->azp, $presenterIds, true))
            || ! is_int($claims->exp ?? null)
            || $claims->exp <= now()->timestamp
            || ! is_string($claims->sub ?? null)
            || ! preg_match('/\A[!-~]{1,255}\z/', $claims->sub)
            || ! is_string($claims->email ?? null)
            || strlen($claims->email) > 255
            || ! filter_var($claims->email, FILTER_VALIDATE_EMAIL)
            || ($claims->email_verified ?? null) !== true) {
            throw $this->invalidToken();
        }

        $name = is_string($claims->name ?? null) ? mb_substr(trim($claims->name), 0, 255) : null;

        return new VerifiedGoogleIdentity($claims->sub, strtolower($claims->email), $name ?: null);
    }

    private function jwks(bool $refresh = false): array
    {
        $fetch = function (): array {
            try {
                $keys = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                    ->get(self::JWKS_URL)->throw()->json();
            } catch (HttpClientException) {
                throw $this->unavailable();
            }

            if (! is_array($keys) || ! is_array($keys['keys'] ?? null) || $keys['keys'] === []) {
                throw $this->unavailable();
            }

            return $keys;
        };

        if (! $refresh) {
            return Cache::remember('identity.google.jwks', now()->addMinutes(5), $fetch);
        }

        $keys = $fetch();
        Cache::put('identity.google.jwks', $keys, now()->addMinutes(5));

        return $keys;
    }

    private function invalidToken(): ApiException
    {
        return new ApiException(401, 'invalid_google_token', 'The Google sign-in token is invalid.');
    }

    private function unavailable(): ApiException
    {
        return new ApiException(503, 'google_sign_in_unavailable', 'Google sign-in is temporarily unavailable.');
    }
}
