<?php

namespace App\Modules\Identity;

use App\Http\Responses\ApiException;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class SignInWithGoogle
{
    public function __construct(private GoogleTokenVerifier $verifier) {}

    public function execute(#[\SensitiveParameter] string $idToken): array
    {
        $google = $this->verifier->verify($idToken);

        try {
            return $this->issueToken($google);
        } catch (UniqueConstraintViolationException) {
            // A concurrent registration may have created the identity or claimed the email.
            return $this->issueToken($google);
        }
    }

    private function issueToken(VerifiedGoogleIdentity $google): array
    {
        return DB::transaction(function () use ($google): array {
            $identity = AuthenticationIdentity::query()
                ->where('provider', 'google')->where('subject', $google->subject)->first();

            $user = $identity
                ? $identity->user()->lockForUpdate()->firstOrFail()
                : $this->register($google);

            $restricted = $user->account_status === 'suspended'
                && DB::table('account_restrictions')->where('user_id', $user->id)->whereNull('ended_at')->exists();
            if (! $user->isActive() && ! $restricted) {
                throw new ApiException(403, 'account_inactive', 'This account is unavailable.');
            }

            $expiresAt = now()->addMinutes(config('sanctum.expiration'));
            $token = $user->createToken('mobile', $restricted ? ['safety-only'] : ['account'], $expiresAt);

            return ['access_token' => $token->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $expiresAt->toISOString(),
                ...($restricted ? ['scope' => 'safety-only'] : [])];
        }, attempts: 3);
    }

    private function register(VerifiedGoogleIdentity $google): User
    {
        if (User::query()->where('email', $google->email)->exists()) {
            throw new ApiException(409, 'account_link_required', 'This sign-in cannot be linked automatically.');
        }

        $user = User::query()->create(['name' => $google->name ?? 'GistKora member', 'email' => $google->email])->refresh();
        $user->identities()->create(['provider' => 'google', 'subject' => $google->subject]);
        $user->profile()->create();

        return $user;
    }
}
