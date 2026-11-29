<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminRole;
use App\Modules\Admin\AdminTrends;

final class RolesPermissions extends AdminPage
{
    protected const PERMISSION = 'administrators';

    protected static ?string $title = 'Roles and permissions';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected function dataFor(Administrator $actor): array
    {
        $roles = AdminRole::cases();
        $all = array_values(array_unique(array_merge(...array_map(fn (AdminRole $role) => $role->permissions(), $roles))));
        $labels = ['statistics' => 'Platform statistics', 'users' => 'User management', 'moderation.private' => 'Private message evidence',
            'moderation.voice' => 'Voice note evidence', 'moderation.evidence' => 'Sensitive evidence', 'moderation.appeal' => 'Appeals'];
        $groups = [];
        foreach ($all as $permission) {
            $group = str_starts_with($permission, 'moderation.') ? 'Moderation'
                : (in_array($permission, ['administrators', 'audits', 'operations'], true) ? 'Administration and operations' : 'Platform');
            $groups[$group][] = [$labels[$permission] ?? AdminTrends::label(str_replace('moderation.', '', $permission)),
                array_map(fn (AdminRole $role) => in_array($permission, $role->permissions(), true), $roles)];
        }

        return ['description' => 'Read-only grants from the current role configuration. Assignment and other case rules still apply.',
            'matrix' => ['roles' => array_map(fn (AdminRole $role) => AdminRole::LABELS[$role->value], $roles), 'groups' => $groups]];
    }
}
