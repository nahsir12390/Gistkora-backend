<?php

namespace App\Modules\Messaging;

use App\Modules\Feed\FeedAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ChatGistAccess
{
    public function __construct(private FeedAccess $feed) {}

    public function source(int $post): ?object
    {
        return DB::table('posts')->where('id', $post)->first(['id', 'community_id']);
    }

    public function visible(int $viewer, object $post): bool
    {
        return $this->feed->posts($viewer, $post->community_id)->where('posts.id', $post->id)->exists();
    }

    public function previews(int $viewer, Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }
        $scopes = DB::table('posts')->whereIn('id', $ids)->get(['id', 'community_id'])->groupBy('community_id');
        $visiblePosts = collect();
        foreach ($scopes as $sourcePosts) {
            $visiblePosts->push(...$this->feed->posts($viewer, $sourcePosts->first()->community_id)
                ->whereIn('posts.id', $sourcePosts->pluck('id'))
                ->get(['posts.id', 'posts.community_id', 'posts.body']));
        }

        $photos = DB::table('post_media')->whereIn('post_id', $visiblePosts->pluck('id'))
            ->selectRaw('post_id, MIN(id) AS id')->groupBy('post_id')->pluck('id', 'post_id');

        return $visiblePosts->keyBy('id')->map(function (object $post) use ($photos): array {
            $base = $post->community_id === null ? '/api/v1' : '/api/v1/communities/'.$post->community_id;
            $image = $photos->get($post->id);

            return [
                'id' => $post->id,
                'community_id' => $post->community_id,
                'body' => mb_substr($post->body ?? '', 0, 240),
                'images' => $image === null ? [] : [['path' => $base.'/posts/'.$post->id.'/media/'.$image]],
            ];
        });
    }
}
