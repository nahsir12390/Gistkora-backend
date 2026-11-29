<?php

namespace App\Modules\Profiles;

use Illuminate\Database\Eloquent\Model;

class ProfilePhoto extends Model
{
    protected $primaryKey = 'user_profile_id';

    public $incrementing = false;

    protected $fillable = ['mime_type', 'width', 'height', 'size_bytes', 'contents'];

    protected $hidden = ['contents'];
}
