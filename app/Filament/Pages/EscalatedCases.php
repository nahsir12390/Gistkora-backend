<?php

namespace App\Filament\Pages;

final class EscalatedCases extends ModerationQueue
{
    protected const MODE = 'escalated';

    protected static ?string $title = 'Escalated cases';
}
