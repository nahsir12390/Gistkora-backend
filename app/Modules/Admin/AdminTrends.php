<?php

namespace App\Modules\Admin;

use App\Models\Administrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AdminTrends
{
    public const CHARTS = [
        'registrations' => ['User registrations', 'statistics'],
        'communities' => ['Community submissions', 'communities'],
        'cases' => ['Moderation cases by status', 'moderation.queue'],
        'reports' => ['Reports by category', 'reports'],
    ];

    public function series(Administrator $actor, string $key, int $days): array
    {
        abort_unless(isset(self::CHARTS[$key]) && $actor->allows(self::CHARTS[$key][1]), 403);
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;

        return Cache::remember("admin:chart:{$actor->role}:{$key}:{$days}", 30, function () use ($key, $days): array {
            $start = today()->subDays($days - 1);
            $end = today()->addDay();
            if (in_array($key, ['registrations', 'communities'], true)) {
                $counts = DB::table($key === 'registrations' ? 'users' : 'communities')
                    ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                    ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')->groupBy('day')->pluck('total', 'day');
                if ($counts->isEmpty()) {
                    return [];
                }
                $series = [];
                for ($index = 0; $index < $days; $index++) {
                    $date = $start->copy()->addDays($index);
                    $series[$date->format('d M')] = (int) ($counts[$date->toDateString()] ?? 0);
                }

                return $series;
            }
            if ($key === 'cases') {
                return DB::table('moderation_cases')->where('created_at', '>=', $start)->where('created_at', '<', $end)
                    ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->orderByDesc('total')
                    ->pluck('total', 'status')->mapWithKeys(fn ($count, $name) => [self::label($name) => (int) $count])->all();
            }
            $counts = [];
            foreach (AdminOverview::REPORTS as $table) {
                $group = DB::table($table)->where('created_at', '>=', $start)->where('created_at', '<', $end)
                    ->selectRaw('reason, COUNT(*) AS total')->groupBy('reason')->pluck('total', 'reason');
                foreach ($group as $category => $number) {
                    $label = self::label($category);
                    $counts[$label] = ($counts[$label] ?? 0) + (int) $number;
                }
            }
            arsort($counts);

            return array_slice($counts, 0, 8, preserve_keys: true);
        });
    }

    public static function label(string $value): string
    {
        return ucfirst(str_replace(['_', '.'], ' ', $value));
    }
}
