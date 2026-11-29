<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use Illuminate\Support\Facades\DB;

final class ModerationDashboard extends AdminPage
{
    protected const PERMISSION = 'moderation.queue';

    protected static ?string $title = 'Moderation dashboard';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';

    public string $period = '30';

    protected function dataFor(Administrator $actor): array
    {
        $days = in_array($this->period, ['0', '7', '30', '90'], true) ? (int) $this->period : 30;
        $cases = DB::table('moderation_cases')->when($days, fn ($query) => $query->where('created_at', '>=', now()->subDays($days)));
        $stats = (array) (clone $cases)->selectRaw("
            COALESCE(SUM(status NOT IN ('resolved', 'dismissed')), 0) AS open_cases,
            COALESCE(SUM(assigned_id IS NULL AND status NOT IN ('resolved','dismissed')), 0) AS unassigned,
            COALESCE(SUM(status = 'under_review'), 0) AS reviewing,
            COALESCE(SUM(priority = 'critical' AND status NOT IN ('resolved','dismissed')), 0) AS critical,
            COALESCE(SUM(status = 'escalated'), 0) AS escalated,
            COALESCE(SUM(status = 'resolved'), 0) AS resolved,
            ROUND(AVG(CASE WHEN status = 'resolved' THEN TIMESTAMPDIFF(MINUTE, created_at, resolved_at) END)) AS resolution_minutes
        ")->first();

        return ['period' => true, 'allTime' => true, 'description' => 'Date range applies to cases by submission date. Account and appeal counts are current.',
            'metrics' => [
                'Open cases' => $stats['open_cases'], 'Unassigned' => $stats['unassigned'], 'Under review' => $stats['reviewing'],
                'Critical open cases' => $stats['critical'], 'Escalated' => $stats['escalated'], 'Resolved' => $stats['resolved'],
                'Average resolution (minutes)' => $stats['resolution_minutes'] ?? 'No resolved cases',
                'Managed active suspensions' => DB::table('account_restrictions')->whereNull('ended_at')->count(),
                'Pending eligibility reviews' => DB::table('users')->where('adult_eligibility_status', 'review_required')->count(),
                'Pending appeals' => DB::table('moderation_appeals')->whereIn('status', ['submitted', 'under_review', 'escalated'])->count(),
            ]];
    }
}
