<?php

namespace App\Modules\Dating;

use App\Modules\Profiles\Interest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class DatingPreference extends Model
{
    protected $fillable = ['min_age', 'max_age', 'location_preference', 'dating_intention_id'];

    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Interest::class, 'dating_preference_interest');
    }
}
