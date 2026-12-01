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
        $resolutionMinutes = DB::connection()->getDriverName() === 'pgsql'
            ? 'TRUNC(EXTRACT(EPOCH FROM (resolved_at - created_at)) / 60)'
            : 'TIMESTAMPDIFF(MINUTE, created_at, resolved_at)';
        $stats = (array) (clone $cases)->selectRaw("
            COUNT(CASE WHEN status NOT IN ('resolved', 'dismissed') THEN 1 END) AS open_cases,
            COUNT(CASE WHEN assigned_id IS NULL AND status NOT IN ('resolved','dismissed') THEN 1 END) AS unassigned,
            COUNT(CASE WHEN status = 'under_review' THEN 1 END) AS reviewing,
            COUNT(CASE WHEN priority = 'critical' AND status NOT IN ('resolved','dismissed') THEN 1 END) AS critical,
            COUNT(CASE WHEN status = 'escalated' THEN 1 END) AS escalated,
            COUNT(CASE WHEN status = 'resolved' THEN 1 END) AS resolved,
            ROUND(AVG(CASE WHEN status = 'resolved' THEN $resolutionMinutes END)) AS resolution_minutes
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
