<?php

namespace App\Modules\SocialGraph;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Connection extends Model
{
    protected $fillable = ['lower_user_id', 'higher_user_id', 'requester_id', 'status', 'introduction'];

    public static function between(int $first, int $second): Builder
    {
        return self::query()->where('lower_user_id', min($first, $second))
            ->where('higher_user_id', max($first, $second));
    }
}
