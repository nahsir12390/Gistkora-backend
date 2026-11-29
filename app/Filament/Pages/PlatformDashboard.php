<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminOverview;
use App\Modules\Admin\AdminTrends;
use Filament\Panel;
use Filament\Support\Components\Attributes\Unexposed;

final class PlatformDashboard extends AdminPage
{
    protected static ?string $title = 'Dashboard';

    protected static ?string $slug = 'dashboard';

    protected static string|\UnitEnum|null $navigationGroup = 'Overview';

    public string $period = '30';

    #[Unexposed]
    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    protected function dataFor(Administrator $actor): array
    {
        $days = in_array($this->period, ['0', '7', '30', '90'], true) ? (int) $this->period : 30;

        $metrics = app(AdminOverview::class)->statistics($actor, $days);
        $registration = $days ? "Registrations in last {$days} days" : 'Registrations (all time)';
        $groups = [
            'Platform snapshot' => ['Registered accounts', 'Active account status', $registration, 'Open moderation cases'],
            'Social and communities' => ['Accepted connections', 'Active dating participation', 'Current mutual matches', 'Personal posts',
                'Active approved communities', 'Pending community submissions'],
            'Safety and eligibility' => ['Verified adult status', 'Eligibility review required', 'Restricted accounts', 'Open reports',
                'Critical moderation cases', 'Pending appeals', 'Suspended accounts'],
        ];
        foreach ($groups as &$group) {
            $group = array_replace(array_intersect_key(array_fill_keys($group, 0), $metrics), array_intersect_key($metrics, array_flip($group)));
        }
        unset($group);

        return ['period' => true, 'allTime' => true, 'metricGroups' => array_filter($groups),
            'chartDays' => $days ?: 90, 'charts' => array_keys(array_filter(AdminTrends::CHARTS, fn ($chart) => $actor->allows($chart[1]))),
            'description' => 'Review account, community and safety activity. The date range applies to registrations and charts. Active account status reflects account standing. Charts show up to 90 days.'];
    }
}
