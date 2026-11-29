<?php

namespace App\Modules\Messaging\Audio;

use Illuminate\Http\UploadedFile;

interface AudioValidator
{
    /** Return the normalized bytes and independently measured duration in milliseconds. */
    public function normalize(UploadedFile $file): array;
}
