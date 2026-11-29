<?php

namespace App\Filament;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Database\Eloquent\Model;

final class LocalAvatar implements AvatarProvider
{
    public function get(Model $record): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', (string) $record->name, -1, PREG_SPLIT_NO_EMPTY) ?: ['A'];
        $initials = mb_strtoupper(mb_substr($words[0], 0, 1).(count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 40 40">'
            .'<circle cx="20" cy="20" r="20" fill="'.e(config('admin-ui.accent')).'"/><text x="20" y="25" text-anchor="middle" fill="white" '
            .'font-family="system-ui,sans-serif" font-weight="700" font-size="14">'.e($initials).'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
