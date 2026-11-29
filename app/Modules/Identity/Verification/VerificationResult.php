<?php

namespace App\Modules\Identity\Verification;

final readonly class VerificationResult
{
    /** Null means there is no conclusive age result. */
    public function __construct(public string $sessionId, public ?bool $isAtLeast18) {}
}
