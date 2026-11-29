<?php

namespace App\Modules\Notifications;

use Illuminate\Support\Facades\DB;

final class NotificationPreferences
{
    public const DEFAULTS = ['messages' => true, 'connections' => true, 'dating' => true, 'feed' => true, 'communities' => true, 'push' => false];

    public function get(int $user): array
    {
        $stored = (array) DB::table('notification_preferences')->where('user_id', $user)->first(array_keys(self::DEFAULTS));

        return array_map('boolval', [...self::DEFAULTS, ...$stored]);
    }

    public function save(int $user, array $input): array
    {
        if ($input !== []) {
            DB::table('notification_preferences')->upsert([['user_id' => $user, ...$input]], ['user_id'], array_keys($input));
        }

        return $this->get($user);
    }
}
