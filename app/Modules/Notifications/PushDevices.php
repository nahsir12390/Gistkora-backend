<?php

namespace App\Modules\Notifications;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PushDevices
{
    public function owned(int $user): Builder
    {
        return DB::table('push_devices')->where('user_id', $user);
    }

    public function register(User $user, int $session, string $device, string $platform, #[\SensitiveParameter] string $token): object
    {
        $hash = hash('sha256', $token);
        $encrypted = Crypt::encryptString($token);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return DB::transaction(function () use ($user, $session, $device, $platform, $hash, $encrypted): object {
                    abort_unless(User::query()->lockForUpdate()->findOrFail($user->id)->isActive(), 403);
                    abort_unless(DB::table('personal_access_tokens')->where('id', $session)
                        ->where('tokenable_id', $user->id)->where('tokenable_type', $user->getMorphClass())->lockForUpdate()->first(), 401);
                    $own = $this->owned($user->id)->where('device_id', $device);
                    $transfer = DB::table('push_devices')->where('token_hash', $hash)->lockForUpdate()->first();
                    $existing = $own->first();
                    if (! $existing && $this->owned($user->id)->count() >= 10) {
                        throw ValidationException::withMessages(['device_id' => 'Remove an existing device first.']);
                    }
                    if ($transfer && $transfer->id !== $existing?->id) {
                        DB::table('push_devices')->where('id', $transfer->id)->delete();
                    }
                    $fields = [
                        'user_id' => $user->id, 'session_id' => $session, 'device_id' => $device, 'platform' => $platform,
                        'token_hash' => $hash, 'encrypted_token' => $encrypted, 'last_active_at' => now(), 'updated_at' => now(),
                    ];
                    if ($existing) {
                        $own->update($fields);
                    } else {
                        DB::table('push_devices')->insert([...$fields, 'created_at' => now()]);
                    }

                    return $own->first(['device_id', 'platform', 'last_active_at']);
                }, attempts: 3);
            } catch (UniqueConstraintViolationException $error) {
                if ($attempt === 1) {
                    throw $error;
                }
            }
        }

        throw new \LogicException('Device registration retry exhausted.');
    }
}
