<?php

namespace App\Modules\Dating;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DatingProfile extends Model
{
    protected $fillable = ['use_main_display_name', 'biography', 'share_biography', 'dating_display_name', 'dating_intention_id', 'participation', 'visibility'];

    protected $casts = ['use_main_display_name' => 'boolean', 'main_interest_ids' => 'array'];

    protected $attributes = ['participation' => 'opted_out', 'visibility' => 'hidden'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function preferences(): HasOne
    {
        return $this->hasOne(DatingPreference::class);
    }

    public function missingFields(): array
    {
        return array_keys(array_filter([
            'biography' => ! $this->use_main_display_name && blank($this->biography),
            'dating_intention_id' => $this->dating_intention_id === null,
        ]));
    }
}
