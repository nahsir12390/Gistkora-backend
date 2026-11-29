<?php

namespace App\Modules\Admin;

use App\Models\Administrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminAudit
{
    public function record(?Administrator $actor, string $action, string $target, ?int $id = null, ?string $reason = null, string $outcome = 'success'): void
    {
        $request = request();
        $correlation = $request->attributes->get('admin_correlation') ?? (string) Str::uuid();
        $request->attributes->set('admin_correlation', $correlation);
        DB::table('administrator_audits')->insert([
            'administrator_id' => $actor?->id, 'action' => $action, 'target' => $target, 'target_id' => $id,
            'reason' => $reason, 'outcome' => $outcome, 'correlation_id' => $correlation, 'created_at' => now(),
        ]);
    }
}
