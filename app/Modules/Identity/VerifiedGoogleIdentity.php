<?php

namespace App\Modules\Identity;

final readonly class VerifiedGoogleIdentity
{
    public function __construct(public string $subject, public string $email, public ?string $name) {}
}
