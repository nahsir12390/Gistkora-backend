<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminAudit;
use App\Modules\Admin\AdminOverview;

final class ReportsOverview extends AdminPage
{
    protected const PERMISSION = 'reports';

    protected static ?string $title = 'Reports overview';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';

    public string $period = '30';

    protected function dataFor(Administrator $actor): array
    {
        $days = in_array($this->period, ['7', '30', '90'], true) ? (int) $this->period : 30;
        app(AdminAudit::class)->record($actor, 'reports.overview_viewed', 'reports');

        return ['period' => true, 'headings' => ['Queue and type', 'Submitted on', 'Category', 'Status', 'Reports'],
            'description' => 'Up to 100 recent date, category and status groups per queue.',
            'rows' => app(AdminOverview::class)->reports($actor, $days)];
    }
}
