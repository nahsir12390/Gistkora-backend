<?php

namespace App\Modules\Messaging\Audio;

use App\Http\Responses\ApiException;
use App\Models\User;
use App\Modules\Messaging\ConversationAccess;
use App\Modules\Messaging\WriteConversations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class VoiceNotes
{
    public function __construct(private AudioValidator $validator, private WriteConversations $writer, private ConversationAccess $access) {}

    public function send(User $actor, int $conversation, string $uuid, UploadedFile $file): array
    {
        $hash = hash_file('sha256', $file->getRealPath());
        if (! is_string($hash)) {
            throw $this->unavailable();
        }
        $result = $this->writer->voice($actor, $conversation, $uuid, $hash);
        if ($result !== null) {
            return $this->withMetadata($result);
        }

        $audio = $this->validator->normalize($file);
        $key = 'audio/'.Str::uuid().'.m4a';
        try {
            if (! Storage::disk('voice_notes')->put($key, $audio['contents'], 'private')) {
                throw $this->unavailable();
            }
            $result = $this->writer->voice($actor, $conversation, $uuid, $hash, [
                'object_key' => $key, 'duration_ms' => $audio['duration_ms'], 'size_bytes' => strlen($audio['contents']), 'mime_type' => 'audio/mp4',
            ]);
        } catch (Throwable $error) {
            $this->cleanup($key);
            throw $error instanceof FilesystemException ? $this->unavailable() : $error;
        }
        if ($result[1] !== 201) {
            $this->cleanup($key);
        }

        return $this->withMetadata($result);
    }

    public function playback(int $viewer, int $conversation, int $message): Response
    {
        $audio = DB::table('private_message_audio as audio')
            ->join('private_messages as message', 'message.id', '=', 'audio.message_id')
            ->where('message.id', $message)->where('message.conversation_id', $conversation)->whereNull('message.deleted_at')
            ->where('message.type', 'voice')
            ->whereExists($this->access->visible($viewer)->where('conversations.id', $conversation)
                ->whereRaw('message.id > COALESCE(own.cleared_through_message_id, 0)')->selectRaw('1'))
            ->first(['audio.object_key', 'audio.mime_type', 'audio.size_bytes']);
        abort_if($audio === null, 404);
        $disk = Storage::disk('voice_notes');
        $headers = ['Content-Type' => $audio->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            if (config('filesystems.disks.voice_notes.driver') === 'local') {
                $path = $disk->path($audio->object_key);
                abort_unless(is_file($path), 404);

                return new BinaryFileResponse($path, 200, $headers, public: false);
            }
            $stream = $disk->readStream($audio->object_key);
        } catch (FilesystemException) {
            abort(404);
        }
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [...$headers, 'Content-Length' => $audio->size_bytes]);
    }

    private function withMetadata(array $result): array
    {
        $metadata = DB::table('private_message_audio')->where('message_id', $result[0]->id)->first(['duration_ms', 'size_bytes', 'mime_type']);
        foreach ((array) $metadata as $key => $value) {
            $result[0]->{$key} = $value;
        }

        return $result;
    }

    private function cleanup(string $key): void
    {
        try {
            if (! Storage::disk('voice_notes')->delete($key)) {
                report(new \RuntimeException('Voice object cleanup failed.'));
            }
        } catch (FilesystemException) {
            report(new \RuntimeException('Voice object cleanup failed.'));
        }
    }

    private function unavailable(): ApiException
    {
        return new ApiException(503, 'voice_storage_unavailable', 'Voice storage is temporarily unavailable.');
    }
}
