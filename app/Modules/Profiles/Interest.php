<?php

namespace App\Modules\Profiles;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\ValidationException;

class Interest extends Model
{
    public $timestamps = false;

    public static function requireSelectable(BelongsToMany $existing, array $requested): void
    {
        $added = array_diff($requested, $existing->pluck('interests.id')->all());
        if ($added !== [] && self::query()->whereIn('id', $added)->where('active', true)->lockForUpdate()->get(['id'])->count() !== count($added)) {
            throw ValidationException::withMessages(['interest_ids' => 'Select active interests from the catalog.']);
        }
    }
}
