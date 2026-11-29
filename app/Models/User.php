<?php

namespace App\Models;

use App\Modules\Dating\DatingProfile;
use App\Modules\Identity\AuthenticationIdentity;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Identity\UserProfile;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public function identities(): HasMany
    {
        return $this->hasMany(AuthenticationIdentity::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function datingProfile(): HasOne
    {
        return $this->hasOne(DatingProfile::class);
    }

    public function isActive(): bool
    {
        return $this->account_status === 'active';
    }

    public function canAccessAdultFeatures(): bool
    {
        return EligibilityPolicy::canAccessAdultFeatures($this);
    }

    public function adultEligibilityStatus(): string
    {
        return $this->adult_eligibility_status === 'ineligible'
            ? 'rejected'
            : ($this->adult_eligibility_status ?? 'pending');
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'age_declaration',
        'age_declared_at',
        'age_policy_version',
        'dating_birth_date',
        'dating_location',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'age_declared_at' => 'immutable_datetime',
        ];
    }
}
