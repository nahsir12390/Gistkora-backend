<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminAudit;
use App\Modules\Admin\AdminOverview;

final class EligibilityOverview extends AdminPage
{
    protected const PERMISSION = 'eligibility';

    protected static ?string $title = 'Eligibility overview';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';

    protected function dataFor(Administrator $actor): array
    {
        app(AdminAudit::class)->record($actor, 'eligibility.overview_viewed', 'eligibility');

        return ['metrics' => app(AdminOverview::class)->eligibility($actor),
            'description' => 'Verified status reflects the stored eligibility decision. Self-declaration is shown separately.'];
    }
}
