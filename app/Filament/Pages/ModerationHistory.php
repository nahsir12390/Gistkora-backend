<?php

namespace App\Filament\Pages;

final class ModerationHistory extends AuditLogs
{
    protected const PERMISSION = 'moderation.audit';

    protected const MODERATION = true;

    protected static ?string $title = 'Moderation history';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';
}
