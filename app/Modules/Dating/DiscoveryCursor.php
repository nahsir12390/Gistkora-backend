<?php

namespace App\Modules\Dating;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final class DiscoveryCursor
{
    public function __construct(private DiscoveryRanking $ranking) {}

    public function encode(int $viewer, int $score, int $profileId, string $purpose = 'discovery'): string
    {
        return Crypt::encryptString(json_encode([
            'scope' => $this->scope($viewer, $purpose), 'score' => $score, 'id' => $profileId,
        ], JSON_THROW_ON_ERROR));
    }

    public function decode(int $viewer, string $cursor, string $purpose = 'discovery'): array
    {
        try {
            $data = json_decode(Crypt::decryptString($cursor), true);
        } catch (DecryptException) {
            $data = null;
        }

        if (($data['scope'] ?? null) !== $this->scope($viewer, $purpose)
            || ! is_int($data['score'] ?? null) || $data['score'] < 0
            || ! is_int($data['id'] ?? null) || $data['id'] < 1) {
            throw ValidationException::withMessages(['cursor' => 'The discovery cursor is invalid.']);
        }

        return $data;
    }

    private function scope(int $viewer, string $purpose): string
    {
        $scope = $purpose === 'discovery'
            ? ['dating-discovery-v1', $viewer, $this->ranking->weights()]
            : ['dating-interaction-list-v1', $viewer, $purpose];

        return hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }
}
