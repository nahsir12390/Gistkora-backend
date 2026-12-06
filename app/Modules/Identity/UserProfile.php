<?php

namespace App\Modules\Identity;

use App\Models\User;
use App\Modules\Profiles\Interest;
use App\Modules\Profiles\ProfilePhoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class UserProfile extends Model
{
    public const ONBOARDING_GOALS = ['friends', 'romance', 'gists', 'communities', 'exploring'];

    protected $fillable = [
        'username', 'display_name', 'biography', 'visibility', 'show_interests',
        'is_discoverable', 'allow_follows', 'allow_connection_requests', 'onboarding_goals',
    ];

    protected $casts = [
        'onboarding_goals' => 'array',
        'show_interests' => 'boolean',
        'is_discoverable' => 'boolean',
        'allow_follows' => 'boolean',
        'allow_connection_requests' => 'boolean',
    ];

    protected $attributes = [
        'visibility' => 'private', 'show_interests' => false, 'is_discoverable' => false,
        'allow_follows' => true, 'allow_connection_requests' => true,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Interest::class, 'profile_interest')->orderBy('interests.name');
    }

    public function photo(): HasOne
    {
        return $this->hasOne(ProfilePhoto::class);
    }

    public function missingRequiredFields(): array
    {
        return array_keys(array_filter([
            'username' => blank($this->username),
            'display_name' => blank($this->display_name),
        ]));
    }
}
