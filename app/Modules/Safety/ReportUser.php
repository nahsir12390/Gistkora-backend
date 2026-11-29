<?php

namespace App\Modules\Safety;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportUser
{
    public const REASONS = ['harassment', 'suspected_underage', 'impersonation', 'spam', 'safety_other', 'bullying', 'fraud',
        'threats', 'hate_speech', 'sexual_harassment', 'non_consensual_intimate_content', 'child_safety'];

    public function submit(User $reporter, int $targetId, string $reason): void
    {
        if ($reporter->id === $targetId) {
            throw ValidationException::withMessages(['target_user_id' => 'Choose another account.']);
        }

        DB::transaction(function () use ($reporter, $targetId, $reason): void {
            $accounts = User::query()->whereKey([$reporter->id, $targetId])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($accounts->get($reporter->id)?->isActive(), 403);

            // A missing target returns the same acknowledgment as a stored report.
            if (! $accounts->has($targetId)) {
                return;
            }

            DB::table('user_reports')->upsert([[
                'reporter_id' => $reporter->id,
                'target_id' => $targetId,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['reporter_id', 'target_id', 'reason'], ['reason']);
        }, attempts: 3);
    }
}
