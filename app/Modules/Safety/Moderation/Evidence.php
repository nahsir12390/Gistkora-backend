<?php

namespace App\Modules\Safety\Moderation;

use App\Models\Administrator;
use App\Modules\Admin\AdminAudit;
use App\Modules\Feed\FeedImages;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

final class Evidence
{
    public function __construct(private Cases $cases, private ReportSources $sources, private AdminAudit $audit) {}

    public function details(Administrator $actor, int $id, string $reason): array
    {
        return $this->read($actor, $id, $reason, false, function (object $case, object $target): array {
            if ($case->source === 'connection_intro_reports') {
                $evidence = DB::table(ReportSources::table($case->source))->where('id', $case->report_id)->value('evidence');

                return ['text' => Crypt::decryptString($evidence), 'images' => []];
            }

            $live = match ($case->type) {
                'account' => DB::table('users')->where('id', $target->target_id)->first(['account_status', 'age_declaration', 'adult_eligibility_status']),
                'community' => DB::table('communities')->where('id', $target->target_id)->first(['name', 'description', 'status']),
                'personal_post', 'community_post' => DB::table('posts')->where('id', $target->target_id)->first(['body', 'deleted_at']),
                'personal_comment', 'community_comment' => DB::table('post_comments')->where('id', $target->comment_id)->first(['body', 'deleted_at']),
                'room_message' => DB::table('room_messages')->where('id', $target->target_id)->first(['body', 'deleted_at']),
                'private_message' => DB::table('private_messages')->where('id', $target->target_id)->first(['body', 'deleted_at']),
                'private_voice' => null,
            };

            $post = in_array($case->type, ['personal_post', 'community_post'], true);

            return [
                'text' => 'Current retained record. Historical content at submission was not captured. '.($live ? implode(' · ', array_filter((array) $live)) : 'Text evidence is unavailable.'),
                'images' => $post ? DB::table('post_media')->where('post_id', $target->target_id)->orderBy('id')->limit(10)->pluck('id')->all() : [],
            ];
        });
    }

    public function image(Administrator $actor, int $id, int $image, string $reason, FeedImages $media): Response
    {
        return $this->read($actor, $id, $reason, false, function (object $case, object $target) use ($image, $media): Response {
            abort_unless(in_array($case->type, ['personal_post', 'community_post'], true), 404);
            $key = DB::table('post_media')->where('post_id', $target->target_id)->where('id', $image)->value('object_key');
            abort_unless(is_string($key) && preg_match('/\Aposts\/[a-f0-9-]{36}\.jpg\z/', $key), 404);

            return $media->response($key);
        }, 'moderation.post_image_read');
    }

    public function grant(Administrator $actor, int $id, string $reason): string
    {
        return $this->read($actor, $id, $reason, false, fn (object $case): string => $case->type, 'moderation.evidence_link_issued');
    }

    public function audio(Administrator $actor, int $id, string $reason): Response
    {
        return $this->read($actor, $id, $reason, true, function (object $case, object $target): Response {
            abort_unless($case->type === 'private_voice' && $target->message_type === 'voice', 404);
            $audio = DB::table('private_message_audio')->where('message_id', $target->target_id)->first(['object_key', 'size_bytes']);
            abort_if($audio === null || ! preg_match('/\Aaudio\/[a-f0-9-]{36}\.m4a\z/', $audio->object_key), 404);
            $disk = Storage::disk('voice_notes');
            $headers = ['Content-Type' => 'audio/mp4', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
            if (config('filesystems.disks.voice_notes.driver') === 'local') {
                $path = $disk->path($audio->object_key);
                abort_unless(is_file($path), 404);

                return new BinaryFileResponse($path, 200, $headers, public: false);
            }
            $stream = $disk->readStream($audio->object_key);
            abort_unless(is_resource($stream), 404);

            return response()->stream(function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            }, 200, [...$headers, 'Content-Length' => $audio->size_bytes]);
        });
    }

    private function read(Administrator $actor, int $id, string $reason, bool $audio, callable $reader, ?string $event = null): mixed
    {
        abort_unless(in_array($reason, ['investigation', 'escalation_review'], true), 422);

        return DB::transaction(function () use ($actor, $id, $reason, $audio, $reader, $event): mixed {
            $case = DB::table('moderation_cases')->where('id', $id)->lockForUpdate()->firstOrFail();
            $actor = $this->cases->authorize($actor, $case, 'moderation.evidence', assigned: true);
            abort_unless(in_array($case->status, ['assigned', 'under_review', 'awaiting_information', 'escalated'], true), 403);
            abort_if(in_array($case->category, ['child_safety', 'non_consensual_intimate_content'], true), 403);
            if ($case->type === 'private_message') {
                abort_unless($actor->allows('moderation.private'), 403);
            }
            if ($case->type === 'private_voice' || $audio) {
                abort_unless($actor->allows('moderation.voice'), 403);
            }
            $evidence = $reader($case, $this->sources->target($case));
            $this->audit->record($actor, $event ?? ($audio ? 'moderation.audio_read' : 'moderation.evidence_read'), 'moderation_case', $id, $reason);

            return $evidence;
        });
    }
}
