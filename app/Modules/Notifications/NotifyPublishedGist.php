<?php

namespace App\Modules\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class NotifyPublishedGist implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $post)
    {
        $this->onConnection('database')->onQueue('push-notifications');
    }

    public function handle(NotificationInbox $inbox): void
    {
        $post = DB::table('posts')->where('id', $this->post)->whereNull('deleted_at')
            ->whereNull('community_id')->whereIn('visibility', ['public', 'connections'])->first();
        if ($post === null || ! config('communications.notifications_enabled')) {
            return;
        }

        $author = $post->author_id;
        $connections = DB::table('connections')->where('status', 'accepted')->where('lower_user_id', $author)
            ->select('higher_user_id as recipient_id')
            ->union(DB::table('connections')->where('status', 'accepted')->where('higher_user_id', $author)->select('lower_user_id as recipient_id'));
        if ($post->visibility === 'public') {
            $connections->union(DB::table('follows')->where('followed_id', $author)->select('follower_id as recipient_id'));
        }
        DB::query()->fromSub($connections, 'recipients')->select('recipient_id')
            ->chunkById(100, function ($recipients) use ($inbox): void {
                foreach ($recipients as $recipient) {
                    $inbox->record((int) $recipient->recipient_id, 'post_published', $this->post);
                }
            }, 'recipient_id');
    }
}
