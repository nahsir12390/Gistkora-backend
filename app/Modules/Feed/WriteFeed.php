<?php

namespace App\Modules\Feed;

use App\Models\User;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Identity\AccountPair;
use App\Modules\Notifications\NotificationInbox;
use App\Modules\Notifications\NotifyPublishedGist;
use Closure;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class WriteFeed
{
    public function __construct(
        private AccountPair $accounts,
        private FeedAccess $access,
        private ReadFeed $reader,
        private FeedImages $images,
        private CommunityAccess $communities,
        private NotificationInbox $notifications,
    ) {}

    public function create(User $actor, array $input, array $files, ?int $community = null): object
    {
        $this->requireContent($input['body'] ?? null, $files !== []);
        $submission = $input['submission_id'] ?? null;
        $hash = $submission === null ? null : hash('sha256', json_encode([
            $community, $input['body'] ?? null, $input['visibility'] ?? 'private',
            array_map(fn ($file) => hash_file('sha256', $file->getRealPath()), $files),
        ], JSON_THROW_ON_ERROR));
        $stored = $this->images->upload($files);
        try {
            $result = $this->withAuthor($actor, $actor->id, function () use ($actor, $input, $stored, $community, $submission, $hash): array {
                if ($submission !== null) {
                    $existing = DB::table('posts')->where('author_id', $actor->id)->where('submission_id', $submission)->first();
                    if ($existing !== null) {
                        abort_unless($existing->submission_hash === $hash, 409);

                        return ['id' => $existing->id, 'created' => false];
                    }
                }
                $id = DB::table('posts')->insertGetId([
                    'author_id' => $actor->id, 'body' => $input['body'] ?? null,
                    'visibility' => $community === null ? ($input['visibility'] ?? 'private') : 'private',
                    'community_id' => $community, 'submission_id' => $submission, 'submission_hash' => $hash, ...$this->timestamps(),
                ]);
                $this->insertImages($id, $stored);
                if ($community === null && in_array($input['visibility'] ?? 'private', ['public', 'connections'], true)
                    && config('communications.notifications_enabled') && config('communications.push_enabled')) {
                    DB::afterCommit(static function () use ($id): void {
                        try {
                            Bus::dispatch(new NotifyPublishedGist($id));
                        } catch (Throwable $error) {
                            Log::warning('Published gist notification could not be queued.', ['exception' => $error::class]);
                        }
                    });
                }

                return ['id' => $id, 'created' => true];
            }, $community);
        } catch (Throwable $error) {
            $this->images->remove(array_column($stored, 'object_key'));
            throw $error;
        }

        if (! $result['created']) {
            $this->images->remove(array_column($stored, 'object_key'));
        }

        return $this->reader->post($actor->id, $result['id'], $community);
    }

    public function edit(User $actor, int $id, array $input, bool $replace, array $files, ?int $community = null): object
    {
        $post = $this->reader->requirePost($actor->id, $id, $community);
        abort_unless($post->author_id === $actor->id, 404);
        $stored = $this->images->upload($files);
        try {
            $old = $this->withPost($actor, $id, function (object $post) use ($actor, $input, $replace, $stored): array {
                abort_unless($post->author_id === $actor->id, 404);
                $media = DB::table('post_media')->where('post_id', $post->id);
                $body = array_key_exists('body', $input) ? $input['body'] : $post->body;
                $selective = array_key_exists('remove_image_ids', $input);
                $remove = $input['remove_image_ids'] ?? [];
                $target = (clone $media)->whereIn('id', $remove);
                if ($selective && $target->count() !== count($remove)) {
                    throw ValidationException::withMessages(['remove_image_ids' => 'One or more images are no longer available on this gist.']);
                }
                $remaining = $replace ? 0 : $media->count() - count($remove);
                if ($remaining + count($stored) > config('feed.image_count')) {
                    throw ValidationException::withMessages(['images' => 'Too many images.']);
                }
                $this->requireContent($body, $remaining + count($stored) > 0);
                DB::table('posts')->where('id', $post->id)->update([
                    'body' => $body, 'visibility' => $input['visibility'] ?? $post->visibility, 'updated_at' => now(),
                ]);
                if (! $replace && ! $selective) {
                    return [];
                }

                $target = $replace ? $media : $target;
                $keys = $target->pluck('object_key')->all();
                $target->delete();
                $this->insertImages($post->id, $stored);

                return $keys;
            }, $community);
        } catch (Throwable $error) {
            $this->images->remove(array_column($stored, 'object_key'));
            throw $error;
        }
        $this->images->remove($old);

        return $this->reader->post($actor->id, $id, $community);
    }

    public function delete(User $actor, int $id, ?int $community = null): void
    {
        $this->withPost($actor, $id, function (object $post) use ($actor): void {
            abort_unless($post->author_id === $actor->id, 404);
            DB::table('posts')->where('id', $post->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        }, $community, activity: false);
    }

    public function like(User $actor, int $id, bool $liked, ?int $community = null): array
    {
        return $this->withPost($actor, $id, function (object $post) use ($actor, $liked): array {
            $likes = DB::table('post_likes')->where('post_id', $post->id);
            $own = (clone $likes)->where('user_id', $actor->id);
            if ($liked && ! $own->exists()) {
                DB::table('post_likes')->insert(['post_id' => $post->id, 'user_id' => $actor->id, 'created_at' => now()]);
            } elseif (! $liked) {
                $own->delete();
            }

            return ['liked' => $liked, 'like_count' => $likes->count()];
        }, $community, activity: $liked);
    }

    public function addComment(User $actor, int $post, string $body, ?int $community = null, ?int $replyTo = null): array
    {
        return $this->withPost($actor, $post, function (object $target) use ($actor, $post, $body, $community, $replyTo): array {
            if ($replyTo !== null) {
                abort_unless($this->access->comments($actor->id)->where('post_comments.post_id', $post)
                    ->where('post_comments.id', $replyTo)->exists(), 404);
            }
            $id = DB::table('post_comments')->insertGetId([
                'post_id' => $post, 'author_id' => $actor->id, 'body' => $body,
                'reply_to_comment_id' => $replyTo, ...$this->timestamps(),
            ]);
            if ($target->author_id !== $actor->id) {
                $this->notifications->record($target->author_id, $community === null ? 'post_comment' : 'community_comment', $id);
            }

            return $this->commentResult($actor->id, $post, $id);
        }, $community);
    }

    public function updateComment(User $actor, int $id, ?string $body, ?int $community = null): array
    {
        $postId = DB::table('post_comments')->where('id', $id)->where('author_id', $actor->id)
            ->whereNull('deleted_at')->value('post_id');
        abort_if($postId === null, 404);

        return $this->withPost($actor, $postId, function () use ($actor, $postId, $id, $body): array {
            $comment = DB::table('post_comments')->where('id', $id)->where('author_id', $actor->id)->whereNull('deleted_at');
            $changes = $body === null ? ['deleted_at' => now()] : ['body' => $body];
            abort_unless($comment->exists(), 404);
            $comment->update([...$changes, 'updated_at' => now()]);

            return $this->commentResult($actor->id, $postId, $body === null ? null : $id);
        }, $community, activity: $body !== null);
    }

    public function report(User $actor, int $post, ?int $comment, string $reason, ?int $community = null): void
    {
        $this->withPost($actor, $post, function (object $visiblePost) use ($actor, $comment, $reason): void {
            $author = $visiblePost->author_id;
            if ($comment !== null) {
                $author = $this->access->comments($actor->id)->where('post_comments.id', $comment)
                    ->where('post_comments.post_id', $visiblePost->id)->value('post_comments.author_id');
                abort_if($author === null, 404);
            }
            if ($author === $actor->id) {
                throw ValidationException::withMessages(['reason' => 'You cannot report your own content.']);
            }

            DB::table('content_reports')->upsert([[
                'reporter_id' => $actor->id, 'post_id' => $visiblePost->id,
                'comment_id' => $comment, 'reason' => $reason, ...$this->timestamps(),
            ]], ['reporter_id', 'post_id', 'target_slot', 'reason'], ['reason']);
        }, $community, membersOnly: false, activity: false);
    }

    public function reportComment(User $actor, int $comment, string $reason, ?int $community = null): void
    {
        $post = DB::table('post_comments')->where('id', $comment)->whereNull('deleted_at')->value('post_id');
        abort_if($post === null, 404);
        $this->report($actor, $post, $comment, $reason, $community);
    }

    private function withPost(User $actor, int $id, Closure $change, ?int $community, bool $membersOnly = true, bool $activity = true): mixed
    {
        $author = DB::table('posts')->where('id', $id)->where('community_id', $community)->whereNull('deleted_at')->value('author_id');
        abort_if($author === null, 404);

        return $this->withAuthor($actor, $author, fn () => $change($this->reader->requirePost($actor->id, $id, $community)), $community, $membersOnly, $activity);
    }

    private function withAuthor(User $actor, int $author, Closure $change, ?int $community, bool $membersOnly = true, bool $activity = true): mixed
    {
        $checked = function (User $owner) use ($change, $community, $membersOnly): mixed {
            abort_unless($owner->canAccessAdultFeatures(), 403);

            if ($community !== null) {
                $this->communities->requireVisible($owner->id, $community, $membersOnly);
            }

            return $change();
        };
        $write = fn () => $actor->id !== $author
            ? $this->accounts->run($actor, $author, $checked)
            : DB::transaction(fn () => $checked(User::query()->lockForUpdate()->findOrFail($actor->id)), attempts: 3);

        if ($community === null) {
            return $write();
        }

        return DB::transaction(function () use ($community, $write, $activity): mixed {
            $locked = DB::table('communities')->where('id', $community)->lockForUpdate()->first();
            abort_if($locked === null, 404);
            if ($activity && $locked->status === 'active') {
                CommunityAccess::requireActivity($locked);
            }

            return $write();
        }, attempts: 3);
    }

    private function commentResult(int $viewer, int $post, ?int $id): array
    {
        return [
            'post_id' => $post,
            'comment' => $id === null ? null : DB::table('post_comments')->where('id', $id)
                ->first(['id', 'author_id', 'body', 'created_at', 'updated_at']),
            'comment_count' => $this->reader->commentCount($viewer, $post),
        ];
    }

    private function requireContent(?string $body, bool $hasImages): void
    {
        if (blank($body) && ! $hasImages) {
            throw ValidationException::withMessages(['body' => 'Add text or an image.']);
        }
    }

    private function insertImages(int $post, array $media): void
    {
        if ($media !== []) {
            DB::table('post_media')->insert(array_map(fn (array $image) => ['post_id' => $post, ...$image], $media));
        }
    }

    private function timestamps(): array
    {
        $now = now();

        return ['created_at' => $now, 'updated_at' => $now];
    }
}
