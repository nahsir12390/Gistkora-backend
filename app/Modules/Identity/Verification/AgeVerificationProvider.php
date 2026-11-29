<?php

namespace App\Modules\Identity\Verification;

use App\Models\User;

interface AgeVerificationProvider
{
    public function initiate(User $user): VerificationSession;

    public function getResult(string $sessionId): VerificationResult;
}
