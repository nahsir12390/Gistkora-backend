<?php

namespace App\Modules\Feed;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ReadFeed
{
    public function __construct(private FeedAccess $access, private FeedPage $pager) {}

    public function page(int $viewer, int $size, ?string $cursor, ?int $author = null, bool $following = false, ?int $community = null): array
    {
        $query = $this->postQuery($viewer, $community);
        if ($author !== null) {
            $query->where('posts.author_id', $author);
        } elseif ($following) {
            $query->whereExists(fn (Builder $edge) => $edge->selectRaw('1')->from('follows')
                ->where('follower_id', $viewer)->whereColumn('followed_id', 'posts.author_id'));
        }
        $scope = $community !== null ? 'community:'.$community : ($author === null ? ($following ? 'following' : 'feed') : 'author:'.$author);
        $page = $this->pager->read($query, 'posts.id', $viewer, $scope, $size, $cursor);
        $page['items'] = $this->includeImages($page['items'], $community, $viewer)->all();

        return $page;
    }

    public function post(int $viewer, int $post, ?int $community = null): object
    {
        $row = $this->postQuery($viewer, $community)->where('posts.id', $post)->first();
        abort_if($row === null, 404);

        return $this->includeImages(collect([$row]), $community, $viewer)->first();
    }

    public function media(int $viewer, int $post, int $media, ?int $community = null): ?string
    {
        return $this->access->posts($viewer, $community)->where('posts.id', $post)
            ->join('post_media', 'post_media.post_id', '=', 'posts.id')->where('post_media.id', $media)
            ->value('post_media.object_key');
    }

    public function commentPage(int $viewer, int $post, int $size, ?string $cursor, ?int $community = null): array
    {
        $this->requirePost($viewer, $post, $community);
        $query = $this->access->comments($viewer)->where('post_comments.post_id', $post)
            ->whereExists($this->access->posts($viewer, $community)->where('posts.id', $post)->selectRaw('1'))
            ->select('post_comments.id', 'post_comments.author_id', 'post_comments.body', 'post_comments.created_at',
                'post_comments.updated_at', 'post_comments.reply_to_comment_id');

        $page = $this->pager->read($query, 'post_comments.id', $viewer, 'comments:'.$post, $size, $cursor);
        $parentIds = $page['items']->pluck('reply_to_comment_id')->filter()->unique();
        $parents = $parentIds->isEmpty() ? collect() : $this->access->comments($viewer)->where('post_comments.post_id', $post)
            ->whereIn('post_comments.id', $parentIds)->get(['post_comments.id', 'post_comments.author_id', 'post_comments.body'])->keyBy('id');
        $authors = $this->authors($page['items']->concat($parents), $viewer);
        $page['items'] = $page['items']->map(function (object $comment) use ($authors, $parents, $viewer) {
            $comment->is_owner = (int) $comment->author_id === $viewer;
            $comment->author = $this->author($authors->get($comment->author_id), $comment->is_owner);
            if ($comment->reply_to_comment_id !== null) {
                $parent = $parents->get($comment->reply_to_comment_id);
                $comment->reply_to = $parent === null ? ['available' => false] : [
                    'available' => true,
                    'author' => $this->author($authors->get($parent->author_id), (int) $parent->author_id === $viewer),
                    'excerpt' => mb_substr($parent->body, 0, 120),
                ];
            }
            unset($comment->reply_to_comment_id);

            return $comment;
        });

        return $page;
    }

    public function requirePost(int $viewer, int $post, ?int $community = null): object
    {
        $row = $this->access->posts($viewer, $community)->where('posts.id', $post)->first(['posts.id', 'posts.author_id', 'posts.body', 'posts.visibility']);
        abort_if($row === null, 404);

        return $row;
    }

    public function commentCount(int $viewer, int $post): int
    {
        return $this->access->comments($viewer)->where('post_comments.post_id', $post)->count();
    }

    private function postQuery(int $viewer, ?int $community): Builder
    {
        $likes = DB::table('post_likes')->whereColumn('post_likes.post_id', 'posts.id');

        return $this->access->posts($viewer, $community)
            ->select('posts.id', 'posts.author_id', 'posts.body', 'posts.visibility', 'posts.created_at', 'posts.updated_at')
            ->selectSub((clone $likes)->selectRaw('COUNT(*)'), 'like_count')
            ->selectSub($likes->where('user_id', $viewer)->selectRaw('1'), 'liked')
            ->selectSub($this->access->comments($viewer)->whereColumn('post_comments.post_id', 'posts.id')->selectRaw('COUNT(*)'), 'comment_count');
    }

    private function includeImages(Collection $posts, ?int $community, int $viewer): Collection
    {
        $images = DB::table('post_media')->whereIn('post_id', $posts->pluck('id'))->orderBy('id')
            ->get(['id', 'post_id', 'width', 'height', 'size_bytes'])->groupBy('post_id');

        $authors = $this->authors($posts, $viewer);

        $prefix = $community === null ? '/api/v1' : '/api/v1/communities/'.$community;

        return $posts->map(function (object $post) use ($images, $prefix, $community, $viewer, $authors): object {

            $post->liked = (bool) $post->liked;
            $post->is_owner = (int) $post->author_id === $viewer;
            $post->author = $this->author($authors->get($post->author_id), $post->is_owner);
            if ($community !== null) {
                $post->community_id = $community;
                unset($post->visibility);
            }
            $post->images = $images->get($post->id, collect())->map(fn (object $image) => [
                'id' => $image->id, 'mime_type' => 'image/jpeg', 'width' => $image->width,
                'height' => $image->height, 'size_bytes' => $image->size_bytes,
                'path' => $prefix.'/posts/'.$post->id.'/media/'.$image->id,
            ])->all();

            return $post;
        });
    }

    private function authors(Collection $content, int $viewer): Collection
    {
        return DB::table('user_profiles as profile')
            ->leftJoin('profile_photos as photo', 'photo.user_profile_id', '=', 'profile.id')
            ->whereIn('profile.user_id', $content->pluck('author_id'))
            ->where(fn (Builder $query) => $query->where('profile.visibility', 'public')->orWhere('profile.user_id', $viewer))
            ->whereNotNull('profile.username')->whereNotNull('profile.display_name')
            ->get(['profile.user_id', 'profile.username', 'profile.display_name', 'photo.user_profile_id as photo_id'])
            ->keyBy('user_id');
    }

    private function author(?object $profile, bool $owner): ?array
    {
        return $profile ? [
            'display_name' => $profile->display_name,
            'username' => $profile->username,
            'photo_path' => $profile->photo_id
                ? ($owner ? '/api/v1/me/profile/photo' : '/api/v1/profiles/'.$profile->username.'/photo')
                : null,
        ] : null;
    }
}
