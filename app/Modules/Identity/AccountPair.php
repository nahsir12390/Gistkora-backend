<?php

namespace App\Modules\Identity;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountPair
{
    public function run(User $actor, int $peerId, Closure $operation, string $field = 'user_id'): mixed
    {
        if ($actor->id === $peerId) {
            throw ValidationException::withMessages([$field => 'Choose another account.']);
        }

        return DB::transaction(function () use ($actor, $peerId, $operation): mixed {
            // Use the same ascending primary-key locks for dating, social writes and blocking.
            $lower = User::query()->lockForUpdate()->findOrFail(min($actor->id, $peerId));
            $higher = User::query()->lockForUpdate()->findOrFail(max($actor->id, $peerId));
            [$lockedActor, $peer] = $lower->id === $actor->id ? [$lower, $higher] : [$higher, $lower];
            abort_unless($lockedActor->isActive(), 403);

            return $operation($lockedActor, $peer);
        }, attempts: 3);
    }
}
