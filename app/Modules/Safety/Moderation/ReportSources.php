<?php

namespace App\Modules\Safety\Moderation;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ReportSources
{
    public const SOURCES = [
        'user_reports' => ['users', 'target_id', 'id', 'account'],
        'connection_intro_reports' => ['users', 'target_id', 'id', 'account'],
        'content_reports' => ['posts', 'post_id', 'author_id', 'post'],
        'community_reports' => ['communities', 'community_id', 'owner_id', 'community'],
        'room_message_reports' => ['room_messages', 'message_id', 'author_id', 'room_message'],
        'private_message_reports' => ['private_messages', 'message_id', 'sender_id', 'private_message'],
    ];

    public function import(): int
    {
        $total = 0;
        foreach (self::SOURCES as $source => [$table, $field, $owner, $kind]) {
            $rows = $this->source($source)->whereIn('r.status', ['open', 'in_review'])
                ->whereNotExists(fn (Builder $q) => $q->from('moderation_cases as c')->where('c.source', $source)->whereColumn('c.report_id', 'r.id')->selectRaw('1'))
                ->orderBy('r.id')->limit(250)->get();
            foreach ($rows as $row) {
                $priority = config('moderation.priorities')[$row->reason] ?? 'normal';
                $total += DB::table('moderation_cases')->insertOrIgnore([
                    'source' => $source, 'report_id' => $row->report_id, 'type' => $this->type($source, $row, $kind),
                    'category' => $row->reason, 'priority' => in_array($priority, ['low', 'normal', 'high', 'critical'], true) ? $priority : 'normal',
                    'created_at' => $row->reported_at, 'updated_at' => now(),
                ]);
            }
        }

        return $total;
    }

    public function target(object $case): object
    {
        $target = $case->source === 'eligibility'
            ? DB::table('adult_eligibility_events')->where('id', $case->report_id)
                ->selectRaw('user_id AS target_id, user_id AS owner_id, NULL AS reporter_id')->first()
            : $this->source($case->source)->where('r.id', $case->report_id)->first();
        abort_if($target === null, 404);

        return $target;
    }

    public static function table(string $source): string
    {
        return $source === 'connection_intro_reports' ? 'connection_introduction_reports' : $source;
    }

    private function source(string $source): Builder
    {
        abort_unless(isset(self::SOURCES[$source]), 404);
        [$table, $field, $owner] = self::SOURCES[$source];
        $query = DB::table(self::table($source).' as r')->join($table.' as t', 't.id', '=', 'r.'.$field)
            ->select('r.id as report_id', 'r.created_at as reported_at', 'r.reporter_id', 'r.reason', 't.id as target_id', 't.'.$owner.' as owner_id');

        return match ($source) {
            'content_reports' => $query->leftJoin('post_comments as comment', fn ($join) => $join
                ->on('comment.id', '=', 'r.comment_id')->on('comment.post_id', '=', 't.id'))
                ->addSelect('r.comment_id', 'comment.author_id as commenter_id', 't.community_id'),
            'private_message_reports' => $query->join('private_conversations as conversation', 'conversation.id', '=', 't.conversation_id')
                ->addSelect('t.type as message_type', 'conversation.lower_user_id', 'conversation.higher_user_id'),
            'room_message_reports' => $query->join('community_rooms as room', 'room.id', '=', 't.room_id')->addSelect('room.community_id', 'room.id as room_id'),
            default => $query,
        };
    }

    private function type(string $source, object $row, string $fallback): string
    {
        return match ($source) {
            'content_reports' => ($row->community_id === null ? 'personal_' : 'community_').($row->comment_id === null ? 'post' : 'comment'),
            'private_message_reports' => $row->message_type === 'voice' ? 'private_voice' : 'private_message',
            default => $fallback,
        };
    }
}
