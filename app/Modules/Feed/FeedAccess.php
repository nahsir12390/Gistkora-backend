<?php

namespace App\Modules\Feed;

use App\Modules\Communities\CommunityAccess;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FeedAccess
{
    public function __construct(private CommunityAccess $communities) {}

    public function posts(int $viewer, ?int $community = null): Builder
    {
        $posts = $this->contentAuthors(DB::table('posts')->whereNull('posts.deleted_at')
            ->where('posts.community_id', $community), $viewer, 'posts.author_id');
        if ($community !== null) {
            return $posts->whereExists($this->communities->visible($viewer)->where('communities.id', $community)->selectRaw('1'));
        }

        return $posts->where(function (Builder $query) use ($viewer): void {
            $query->where('posts.author_id', $viewer)->orWhere('posts.visibility', 'public')
                ->orWhere(fn (Builder $connected) => $connected->where('posts.visibility', 'connections')
                    ->whereExists(fn (Builder $edge) => $edge->selectRaw('1')->from('connections')
                        ->where('status', 'accepted')
                        ->whereRaw('lower_user_id = LEAST(?, posts.author_id)', [$viewer])
                        ->whereRaw('higher_user_id = GREATEST(?, posts.author_id)', [$viewer])));
        });
    }

    public function comments(int $viewer): Builder
    {
        return $this->contentAuthors(DB::table('post_comments')->whereNull('post_comments.deleted_at'), $viewer, 'post_comments.author_id');
    }

    private function contentAuthors(Builder $query, int $viewer, string $authorColumn): Builder
    {
        EligibilityPolicy::filterAdultAccounts($query->join('users as content_author', 'content_author.id', '=', $authorColumn), 'content_author');

        return UserBlock::excludePeers($query, $viewer, $authorColumn);
    }
}
