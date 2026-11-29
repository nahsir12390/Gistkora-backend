<?php

namespace App\Modules\Safety\Moderation;

use App\Models\User;
use App\Modules\Admin\AdminAudit;
use Illuminate\Support\Facades\DB;

final class Restrictions
{
    public function suspend(User $user, int $decision, ?int $hours): void
    {
        abort_unless($user->isActive(), 409);
        DB::table('account_restrictions')->insert([
            'user_id' => $user->id, 'decision_id' => $decision, 'expires_at' => $hours === null ? null : now()->addHours($hours),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $user->forceFill(['account_status' => 'suspended'])->save();
        $user->tokens()->delete();
    }

    public function reinstate(User $user, ?int $decision, bool $expired = false): bool
    {
        $restriction = DB::table('account_restrictions')->where('user_id', $user->id)->whereNull('ended_at')->lockForUpdate()->first();
        if ($restriction === null || ($expired && ($restriction->expires_at === null || now()->lt($restriction->expires_at)))) {
            return false;
        }
        abort_unless($user->account_status === 'suspended', 409);
        DB::table('account_restrictions')->where('id', $restriction->id)->update(['ended_at' => now(), 'updated_at' => now()]);
        $user->forceFill(['account_status' => 'active'])->save();
        $user->tokens()->delete();
        if ($expired) {
            $this->notice($user->id, 'suspension_expired', $decision);
            app(AdminAudit::class)->record(null, 'moderation.suspension_expired', 'account_restriction', $restriction->id);
        }

        return true;
    }

    public function expire(): int
    {
        $count = 0;
        $users = DB::table('account_restrictions')->whereNull('ended_at')->where('expires_at', '<=', now())->orderBy('expires_at')->limit(250)->pluck('user_id');
        foreach ($users as $id) {
            $count += DB::transaction(function () use ($id): bool {
                $user = User::query()->lockForUpdate()->findOrFail($id);

                return $this->reinstate($user, null, expired: true);
            }, attempts: 3) ? 1 : 0;
        }

        return $count;
    }

    public function notice(int $user, string $type, ?int $decision): void
    {
        DB::table('essential_account_notices')->insert([
            'user_id' => $user, 'type' => $type, 'decision_id' => $decision, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
