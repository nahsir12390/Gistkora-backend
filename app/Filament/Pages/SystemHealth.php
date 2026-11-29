<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminOverview;

final class SystemHealth extends AdminPage
{
    protected const PERMISSION = 'operations';

    protected static ?string $title = 'System health';

    protected static string|\UnitEnum|null $navigationGroup = 'Operations';

    protected function dataFor(Administrator $actor): array
    {
        $health = app(AdminOverview::class)->health($actor);
        $services = [
            'Core infrastructure' => [
                ['Laravel application', 'Laravel application', 'The administration request completed.'],
                ['MariaDB', 'Database', 'Lightweight query over the configured database connection.'],
                ['Private storage', 'Private voice storage (local directory)', 'Checks the local voice directory for read and write access.'],
                ['Queue configuration', 'Queue driver', 'Check the worker or supervisor separately. An empty backlog does not verify worker activity.'],
                ['Pending database jobs', 'Pending database jobs', 'Unreserved records on the configured database queue.'],
                ['Failed jobs', 'Failed jobs stored', 'Stored queue failures. Review worker logs when this count increases.'],
            ],
            'Real-time infrastructure' => [['Laravel Reverb', 'Reverb', 'Verify the WebSocket endpoint and channel authorization in staging.']],
            'External integrations' => [['Google sign-in', 'Google sign-in', 'Verify sign-in with an approved Google client in staging.'],
                ['Firebase Cloud Messaging', 'Firebase', 'Verify delivery on an authorized staging device.']],
            'Media processing' => [['FFmpeg', 'FFmpeg', 'Run an approved audio encoding sample in staging.'],
                ['FFprobe', 'FFprobe', 'Verify execution under the application service account.']],
        ];
        foreach ($services as &$group) {
            foreach ($group as &$item) {
                [$label, $key, $hint] = $item;
                $value = $health[$key];
                $configured = is_string($value) && (str_contains(strtolower($value), 'configured'));
                $state = match (true) {
                    is_numeric($value) => 'Available',
                    $configured => 'Configured',
                    $value === 'Unverified' => 'Not verified',
                    $value === 'Unavailable' && ! in_array($key, ['Database', 'Private voice storage (local directory)'], true) => 'Not configured',
                    default => $value,
                };
                $item = [$label, $state, (is_numeric($value) || $configured ? $value.'. ' : '').$hint];
            }
            unset($item);
        }

        return ['description' => 'Local checks and configuration signals. External service connectivity is not probed here.', 'healthGroups' => $services];
    }
}
