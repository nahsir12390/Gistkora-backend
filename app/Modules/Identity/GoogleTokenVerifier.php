<?php

namespace App\Modules\Identity;

interface GoogleTokenVerifier
{
    public function verify(#[\SensitiveParameter] string $token): VerifiedGoogleIdentity;
}
