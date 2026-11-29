<?php

namespace App\Modules\Messaging\Audio;

use App\Http\Responses\ApiException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class FfmpegAudioValidator implements AudioValidator
{
    public function normalize(UploadedFile $file): array
    {
        $finder = new ExecutableFinder;
        $probe = $this->binary($finder, config('communications.ffprobe'));
        $encoder = $this->binary($finder, config('communications.ffmpeg'));
        if (! $probe || ! $encoder) {
            throw $this->unavailable();
        }
        $source = $file->getRealPath();
        $max = config('communications.voice_max_seconds');
        $this->duration($probe, $source, $max);
        $path = tempnam(sys_get_temp_dir(), 'gistkora-audio-');
        if ($path === false) {
            throw $this->unavailable();
        }

        try {
            $this->run([$encoder, '-nostdin', '-v', 'error', '-xerror', '-err_detect', 'explode',
                '-protocol_whitelist', 'file', '-f', 'mov', '-enable_drefs', '0', '-i', $source,
                '-t', (string) ($max + 1), '-map', '0:a:0', '-map_metadata', '-1', '-map_chapters', '-1',
                '-ac', '1', '-ar', '24000', '-c:a', 'aac', '-profile:a', 'aac_low', '-b:a', '48k',
                '-movflags', '+faststart', '-f', 'ipod', '-y', $path]);
            $duration = $this->duration($probe, $path, $max);
            $bytes = file_get_contents($path);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > config('communications.voice_max_kib') * 1024) {
                throw $this->invalid();
            }

            return ['contents' => $bytes, 'duration_ms' => $duration];
        } finally {
            unlink($path);
        }
    }

    private function duration(string $probe, string $path, int $max): int
    {
        $metadata = json_decode($this->run([$probe, '-v', 'error', '-protocol_whitelist', 'file',
            '-f', 'mov', '-enable_drefs', '0', '-show_entries',
            'format=duration:stream=codec_type,codec_name,profile', '-of', 'json', $path]), true);
        $streams = $metadata['streams'] ?? [];
        $stream = $streams[0] ?? [];
        $duration = $metadata['format']['duration'] ?? null;
        if (count($streams) !== 1 || ($stream['codec_type'] ?? null) !== 'audio'
            || ($stream['codec_name'] ?? null) !== 'aac' || ($stream['profile'] ?? null) !== 'LC'
            || ! is_numeric($duration) || (float) $duration <= 0 || (float) $duration > $max) {
            throw $this->invalid();
        }

        return (int) ceil((float) $duration * 1000);
    }

    private function binary(ExecutableFinder $finder, string $name): ?string
    {
        if (str_contains($name, '/') || str_contains($name, '\\')) {
            return is_file($name) && (DIRECTORY_SEPARATOR === '\\' || is_executable($name)) ? $name : null;
        }

        return $finder->find($name);
    }

    private function run(array $command): string
    {
        try {
            $process = new Process($command, timeout: 15);
            $process->run();
        } catch (\RuntimeException) {
            throw $this->unavailable();
        }
        if (! $process->isSuccessful()) {
            throw $this->invalid();
        }

        return $process->getOutput();
    }

    private function invalid(): ValidationException
    {
        return ValidationException::withMessages(['audio' => 'Upload valid AAC-LC audio within the recording limit.']);
    }

    private function unavailable(): ApiException
    {
        return new ApiException(503, 'voice_processing_unavailable', 'Voice processing is temporarily unavailable.');
    }
}
