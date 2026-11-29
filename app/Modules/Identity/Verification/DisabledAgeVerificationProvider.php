<?php

namespace App\Modules\Identity\Verification;

use App\Http\Responses\ApiException;
use App\Models\User;

final class DisabledAgeVerificationProvider implements AgeVerificationProvider
{
    public function initiate(User $user): VerificationSession
    {
        $this->unavailable();
    }

    public function getResult(string $sessionId): VerificationResult
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new ApiException(503, 'age_verification_unavailable', 'Independent age verification is unavailable.');
    }
}
