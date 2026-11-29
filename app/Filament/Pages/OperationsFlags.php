<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminOverview;

final class OperationsFlags extends AdminPage
{
    protected const PERMISSION = 'operations';

    protected static ?string $title = 'Feature flags';

    protected static string|\UnitEnum|null $navigationGroup = 'Operations';

    protected function dataFor(Administrator $actor): array
    {
        $notes = [
            'Adult and profile eligibility apply.', 'Mutual consent and eligibility apply.', 'Community access and room authorization apply.',
            'Requires an accepted connection and current adult eligibility.', 'Requires approved audio tooling and private storage.',
            'Optional inbox. Essential account notices are separate.', 'Requires opt-in, a queue worker and verified Firebase delivery.',
        ];
        $rows = app(AdminOverview::class)->flags($actor);

        return ['description' => 'Read-only runtime flags. Rollout requires controlled configuration and review.',
            'headings' => ['Feature', 'Configured', 'Effective', 'Requires', 'Rollout conditions'],
            'rows' => array_map(fn ($row, $note) => [...$row, $note], $rows, $notes)];
    }
}
