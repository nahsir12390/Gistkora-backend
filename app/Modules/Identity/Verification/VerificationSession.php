<?php

namespace App\Modules\Identity\Verification;

use DateTimeImmutable;

final readonly class VerificationSession
{
    public function __construct(public string $id, public DateTimeImmutable $expiresAt) {}
}
