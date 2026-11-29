<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use Filament\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

abstract class AdminPage extends Page
{
    protected const PERMISSION = 'statistics';

    protected string $view = 'admin.overview';

    #[Unexposed]
    public static function getNavigationIcon(): Heroicon
    {
        return match (class_basename(static::class)) {
            'PlatformDashboard' => Heroicon::OutlinedSquares2x2,
            'Users' => Heroicon::OutlinedUsers,
            'Communities' => Heroicon::OutlinedBuildingOffice2,
            'Interests' => Heroicon::OutlinedTag,
            'Administrators' => Heroicon::OutlinedUserCircle,
            'RolesPermissions' => Heroicon::OutlinedKey,
            'ModerationDashboard' => Heroicon::OutlinedChartBar,
            'ModerationQueue' => Heroicon::OutlinedQueueList,
            'AssignedCases' => Heroicon::OutlinedInboxStack,
            'EscalatedCases' => Heroicon::OutlinedArrowTrendingUp,
            'EligibilityReviews', 'EligibilityOverview' => Heroicon::OutlinedIdentification,
            'AccountRestrictions' => Heroicon::OutlinedHandRaised,
            'ModerationAppeals' => Heroicon::OutlinedScale,
            'ModerationHistory', 'AuditLogs' => Heroicon::OutlinedClock,
            'ReportsOverview' => Heroicon::OutlinedDocumentChartBar,
            'SystemHealth' => Heroicon::OutlinedServerStack,
            'OperationsFlags' => Heroicon::OutlinedFlag,
            default => Heroicon::OutlinedDocument,
        };
    }

    #[Unexposed]
    public static function getNavigationSort(): ?int
    {
        return match (class_basename(static::class)) {
            'PlatformDashboard' => 0,
            'Users', 'ModerationDashboard', 'Administrators', 'SystemHealth' => 10,
            'Communities', 'ModerationQueue', 'RolesPermissions', 'OperationsFlags' => 20,
            'Interests', 'AssignedCases', 'AuditLogs' => 30,
            'EscalatedCases' => 40,
            'AccountRestrictions' => 50,
            'EligibilityReviews' => 60,
            'ModerationAppeals' => 70,
            'ModerationHistory' => 80,
            'EligibilityOverview' => 90,
            'ReportsOverview' => 100,
            default => parent::getNavigationSort(),
        };
    }

    public static function canAccess(): bool
    {
        $actor = Auth::guard('admin')->user();

        return $actor instanceof Administrator && $actor->allows(static::PERMISSION);
    }

    protected function actor(): Administrator
    {
        abort_unless(static::canAccess(), 403);

        return Auth::guard('admin')->user();
    }

    #[Unexposed]
    public function getAdminData(): array
    {
        return $this->dataFor($this->actor());
    }

    abstract protected function dataFor(Administrator $actor): array;
}
