<?php

namespace App\Modules\Feed;

use App\Http\Responses\ApiException;
use App\Modules\Media\NormalizeJpeg;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class FeedImages
{
    public function __construct(private NormalizeJpeg $images) {}

    public function upload(array $files): array
    {
        $stored = [];
        try {
            foreach ($files as $index => $file) {
                $image = $this->images->encode($file, 1600, 1048576, "images.$index", 'feed_image_unavailable');
                $key = 'posts/'.Str::uuid().'.jpg';
                $stored[] = [
                    'object_key' => $key, 'width' => $image['width'],
                    'height' => $image['height'], 'size_bytes' => $image['size_bytes'],
                ];
                if (! $this->disk()->put($key, $image['contents'], 'private')) {
                    throw $this->unavailable();
                }
            }
        } catch (Throwable $exception) {
            $this->remove(array_column($stored, 'object_key'));
            throw $exception instanceof FilesystemException ? $this->unavailable() : $exception;
        }

        return $stored;
    }

    public function response(?string $key): StreamedResponse
    {
        $stream = $key === null ? null : $this->stream($key);
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function stream(string $key)
    {
        try {
            return $this->disk()->readStream($key);
        } catch (FilesystemException) {
            return null;
        }
    }

    public function remove(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                if (! $this->disk()->delete($key)) {
                    report(new \RuntimeException('A feed media object could not be removed.'));
                }
            } catch (FilesystemException) {
                report(new \RuntimeException('A feed media object could not be removed.'));
            }
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk('feed_media');
    }

    private function unavailable(): ApiException
    {
        return new ApiException(503, 'feed_image_unavailable', 'Image uploads are temporarily unavailable.');
    }
}
