<?php

namespace App\Modules\Dating;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DatingMatch extends Model
{
    public $timestamps = false;

    protected $fillable = ['lower_user_id', 'higher_user_id', 'status', 'matched_at', 'unmatched_at', 'end_reason'];

    protected $attributes = ['status' => 'active'];

    public static function between(int $first, int $second): Builder
    {
        return self::query()->where('lower_user_id', min($first, $second))
            ->where('higher_user_id', max($first, $second));
    }
}
