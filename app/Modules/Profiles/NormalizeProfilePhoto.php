<?php

namespace App\Modules\Profiles;

use App\Modules\Media\NormalizeJpeg;
use Illuminate\Http\UploadedFile;

final class NormalizeProfilePhoto
{
    public function __construct(private NormalizeJpeg $images) {}

    public function encode(UploadedFile $upload): array
    {
        return $this->images->encode($upload, 512, 65535, 'photo', 'profile_photo_unavailable');
    }
}
