<?php

namespace App\Modules\Profiles;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class ProfilePhoto extends Model
{
    protected $primaryKey = 'user_profile_id';

    public $incrementing = false;

    protected $fillable = ['mime_type', 'width', 'height', 'size_bytes', 'contents'];

    protected $hidden = ['contents'];

    protected function contents(): Attribute
    {
        $encoded = $this->getConnection()->getDriverName() === 'pgsql';

        return Attribute::make(
            get: fn (string $value): string => $encoded ? (base64_decode($value, true) ?: '') : $value,
            set: fn (string $value): string => $encoded ? base64_encode($value) : $value,
        );
    }
}
