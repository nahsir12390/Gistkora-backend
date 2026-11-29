<?php

namespace App\Modules\Dating;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DatingInteraction extends Model
{
    protected $fillable = ['actor_id', 'target_id', 'type', 'suppressed_until', 'ended_at', 'end_reason'];

    protected $casts = ['suppressed_until' => 'immutable_datetime'];

    public static function activeFrom(int $actor, int $target): Builder
    {
        return self::query()->where('actor_id', $actor)->where('target_id', $target)->where('active_slot', 1);
    }
}
