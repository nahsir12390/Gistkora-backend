<?php

namespace App\Modules\Media;

use App\Http\Responses\ApiException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class NormalizeJpeg
{
    public function encode(UploadedFile $upload, int $edge, int $maxBytes, string $field, string $unavailableCode): array
    {
        if (! extension_loaded('gd') || ! function_exists('imagejpeg')) {
            throw new ApiException(503, $unavailableCode, 'Image uploads are temporarily unavailable.');
        }

        $bytes = $upload->get();
        $source = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
        if ($source === false) {
            throw ValidationException::withMessages([$field => 'The image could not be decoded.']);
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, $edge / max($sourceWidth, $sourceHeight));
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);

        foreach ([85, 65, 45, 25] as $quality) {
            ob_start();
            try {
                $encoded = imagejpeg($image, null, $quality);
                $jpeg = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            if ($encoded && is_string($jpeg) && $jpeg !== '' && strlen($jpeg) <= $maxBytes) {
                return ['mime_type' => 'image/jpeg', 'width' => $width, 'height' => $height, 'size_bytes' => strlen($jpeg), 'contents' => $jpeg];
            }
        }

        throw ValidationException::withMessages([$field => 'The image could not be compressed to the supported size.']);
    }
}
