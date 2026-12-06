<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\IsolatedDatabaseTestCase;

class SocialFeedTest extends IsolatedDatabaseTestCase
{
    private const POSTS = '/api/v1/posts';

    public function test_submission_id_deduplicates_retries_and_is_scoped_to_author(): void
    {
        $owner = $this->adult();
        $other = $this->adult();
        $input = ['body' => 'Retry me', 'submission_id' => 'e57d42a0-32c4-4bd9-9bc0-8d0d413e9211'];
        $headers = $this->headers($owner);
        $id = $this->postJson(self::POSTS, $input, $headers)->assertCreated()->json('data.id');
        $this->postJson(self::POSTS, $input, $headers)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson(self::POSTS, [...$input, 'body' => 'Different'], $headers)->assertConflict();
        $this->assertDatabaseCount('posts', 1);
        $otherId = $this->postJson(self::POSTS, $input, $this->headers($other))->assertCreated()->json('data.id');
        $this->assertNotEquals($id, $otherId);
        $this->assertDatabaseCount('posts', 2);
        $headers = $this->headers($owner);
        $this->deleteJson(self::POSTS.'/'.$id, [], $headers)->assertNoContent();
        $this->postJson(self::POSTS, $input, $headers)->assertNotFound();
        $this->assertDatabaseCount('posts', 2);
    }

    public function test_owner_creates_edits_lists_and_deletes_posts_without_leaking_profile_data(): void
    {
        $owner = $this->adult();
        $owner->profile()->create(['username' => 'visible_member', 'display_name' => 'Member', 'visibility' => 'public']);
        $headers = $this->headers($owner);
        $this->postJson(self::POSTS, [], $headers)->assertUnprocessable()->assertJsonValidationErrors(['body'], 'error.fields');
        $id = $this->postJson(self::POSTS, ['body' => 'Original', 'author_id' => 123, 'email' => 'spoof@example.test'], $headers)
            ->assertCreated()->assertJsonPath('data.author_id', $owner->id)->assertJsonPath('data.visibility', 'private')->json('data.id');
        $path = self::POSTS.'/'.$id;
        $this->getJson('/api/v1/me/posts', $headers)->assertJsonPath('data.items.0.id', $id);
        $viewer = $this->adult();
        $this->getJson($path, $this->headers($viewer))->assertNotFound();
        $headers = $this->headers($owner);
        $this->patchJson($path, ['body' => 'Updated', 'visibility' => 'public'], $headers)->assertOk()->assertJsonPath('data.body', 'Updated');
        $this->patchJson($path, ['body' => null], $headers)->assertUnprocessable();
        $viewerHeaders = $this->headers($viewer);
        $this->getJson($path, $viewerHeaders)->assertOk()
            ->assertJsonMissingPath('data.email')->assertJsonPath('data.author.username', 'visible_member')->assertJsonMissingPath('data.author.email')->assertJsonMissingPath('data.age_declaration');
        $this->getJson('/api/v1/profiles/visible_member/posts', $viewerHeaders)->assertJsonPath('data.items.0.id', $id);
        $this->patchJson($path, ['body' => 'unauthorized'], $viewerHeaders)->assertNotFound();
        $this->deleteJson($path, [], $viewerHeaders)->assertNotFound();
        $this->deleteJson($path, [], $this->headers($owner))->assertNoContent();
        $viewerHeaders = $this->headers($viewer);
        $this->getJson($path, $viewerHeaders)->assertNotFound();
        $this->getJson('/api/v1/feed', $viewerHeaders)->assertJsonCount(0, 'data.items');
        $this->assertSoftDeleted('posts', ['id' => $id]);
    }

    public function test_connections_only_requires_accepted_social_connection_and_blocking_overrides_it(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $id = $this->makePost($owner, 'connections');
        $path = self::POSTS.'/'.$id;
        DB::table('follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $owner->id, 'created_at' => now()]);
        $pair = ['lower_user_id' => $owner->id, 'higher_user_id' => $viewer->id];
        DB::table('dating_matches')->insert([...$pair, 'matched_at' => now()]);
        DB::table('connections')->insert([...$pair, 'requester_id' => $viewer->id, 'status' => 'pending']);
        $headers = $this->headers($viewer);
        $this->getJson($path, $headers)->assertNotFound();
        $this->getJson('/api/v1/feed?scope=following', $headers)->assertJsonCount(0, 'data.items');
        $this->postJson($path.'/like', [], $headers)->assertNotFound();
        $this->postJson($path.'/comments', ['body' => 'Hidden'], $headers)->assertNotFound();
        DB::table('connections')->where($pair)->update(['status' => 'accepted']);
        $this->getJson($path, $headers)->assertOk();
        $this->getJson('/api/v1/feed?scope=following', $headers)->assertJsonCount(1, 'data.items');
        $own = $this->makePost($viewer, 'public');
        $this->putJson('/api/v1/users/'.$viewer->id.'/block', [], $this->headers($owner))->assertNoContent();
        $this->getJson(self::POSTS.'/'.$own, $this->headers($owner))->assertNotFound();
        $this->getJson($path, $this->headers($viewer))->assertNotFound();
        $this->getJson('/api/v1/feed?scope=following', $this->headers($viewer))->assertJsonCount(0, 'data.items');
    }

    public function test_private_media_is_normalized_and_only_delivered_through_post_access_rules(): void
    {
        Storage::fake('feed_media');
        $owner = $this->adult();
        $viewer = $this->adult();
        $headers = [...$this->headers($owner), 'Accept' => 'application/json'];
        $this->post(self::POSTS, ['images' => [UploadedFile::fake()->createWithContent('spoof.jpg', 'not a JPEG')]], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['images.0'], 'error.fields');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
        $upload = $this->post(self::POSTS, [
            'images' => [UploadedFile::fake()->createWithContent('original.png', $png.'original-metadata-marker')],
        ], $headers);
        if (! extension_loaded('gd')) {
            $upload->assertServiceUnavailable();
            $this->assertDatabaseCount('posts', 0);

            return;
        }
        $upload->assertCreated()->assertJsonPath('data.images.0.mime_type', 'image/jpeg')
            ->assertJsonPath('data.images.0.width', 1)->assertJsonMissingPath('data.images.0.object_key');
        $path = $upload->json('data.images.0.path');
        $post = $upload->json('data.id');
        $key = DB::table('post_media')->value('object_key');
        Storage::disk('feed_media')->assertExists($key);
        $bytes = $this->get($path, $headers)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->streamedContent();
        $this->assertStringStartsWith("\xff\xd8", $bytes);
        $this->assertStringNotContainsString('original-metadata-marker', $bytes);
        $this->getJson($path, $this->headers($viewer))->assertNotFound();
        Auth::forgetGuards();
        $this->getJson($path)->assertUnauthorized();
        $headers = $this->headers($owner);
        $this->patchJson(self::POSTS.'/'.$post, ['visibility' => 'public'], $headers)->assertOk();
        $this->get($path, $this->headers($viewer))->assertOk();
        $headers = [...$this->headers($owner), 'Accept' => 'application/json'];
        $replacement = $this->post(self::POSTS.'/'.$post, [
            '_method' => 'PATCH', 'replace_images' => '1',
            'images' => [UploadedFile::fake()->createWithContent('replacement.png', $png)],
        ], $headers)->assertOk();
        Storage::disk('feed_media')->assertMissing($key);
        $this->getJson($path, $headers)->assertNotFound();
        $path = $replacement->json('data.images.0.path');
        $key = DB::table('post_media')->value('object_key');
        Storage::disk('feed_media')->assertExists($key);
        $this->patchJson(self::POSTS.'/'.$post, ['replace_images' => true], $headers)->assertUnprocessable();
        $this->patchJson(self::POSTS.'/'.$post, ['replace_images' => true, 'body' => 'Text now'], $headers)->assertOk()
            ->assertJsonPath('data.images', []);
        Storage::disk('feed_media')->assertMissing($key);
        $this->getJson($path, $headers)->assertNotFound();
    }

    public function test_inactive_and_unverified_accounts_cannot_read_or_write_feed_content(): void
    {
        $owner = $this->adult();
        $id = $this->makePost($owner);
        Auth::forgetGuards();
        $this->getJson('/api/v1/feed')->assertUnauthorized();
        foreach ([
            $this->adult(['account_status' => 'suspended']),
            $this->adult(['age_declaration' => 'underage']),
            $this->adult(['adult_eligibility_status' => 'review_required', 'age_declaration' => 'self_declared_adult']),
        ] as $account) {
            $headers = $this->headers($account);
            $this->getJson(self::POSTS.'/'.$id, $headers)->assertForbidden();
            $this->postJson(self::POSTS, ['body' => 'Forbidden'], $headers)->assertForbidden();
        }
        $owner->forceFill(['account_status' => 'suspended'])->save();
        $this->getJson(self::POSTS.'/'.$id, $this->headers($this->adult()))->assertNotFound();
    }

    public function test_like_and_unlike_return_idempotent_viewer_state_and_counts(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $path = self::POSTS.'/'.$this->makePost($owner);
        $headers = $this->headers($viewer);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($path.'/like', [], $headers)->assertExactJson(['data' => ['liked' => true, 'like_count' => 1]]);
        }
        $this->getJson($path, $headers)->assertJsonPath('data.liked', true)->assertJsonPath('data.like_count', 1);
        $this->getJson($path, $this->headers($owner))->assertJsonPath('data.liked', false);
        $headers = $this->headers($viewer);
        for ($i = 0; $i < 2; $i++) {
            $this->deleteJson($path.'/like', [], $headers)->assertExactJson(['data' => ['liked' => false, 'like_count' => 0]]);
        }
        $this->assertDatabaseCount('post_likes', 0);
    }

    public function test_comments_are_owner_edited_and_blocked_comments_do_not_inflate_visible_counts(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $author = $this->adult();
        $post = self::POSTS.'/'.$this->makePost($owner);
        $headers = $this->headers($author);
        $id = $this->postJson($post.'/comments', ['body' => 'Hello'], $headers)->assertCreated()
            ->assertJsonPath('data.comment_count', 1)->json('data.comment.id');
        $paths = '/api/v1/comments/'.$id;
        $this->patchJson($paths, ['body' => 'Edited'], $headers)->assertJsonPath('data.comment.body', 'Edited');
        $viewerHeaders = $this->headers($viewer);
        $this->patchJson($paths, ['body' => 'Forged'], $viewerHeaders)->assertNotFound();
        $this->deleteJson($paths, [], $viewerHeaders)->assertNotFound();
        $this->getJson($post.'/comments', $viewerHeaders)->assertJsonCount(1, 'data.items');
        $this->putJson('/api/v1/users/'.$author->id.'/block', [], $viewerHeaders)->assertNoContent();
        $this->getJson($post.'/comments', $viewerHeaders)->assertJsonCount(0, 'data.items');
        $this->getJson($post, $viewerHeaders)->assertJsonPath('data.comment_count', 0);
        $this->deleteJson($paths, [], $this->headers($author))->assertJsonPath('data.comment_count', 0);
        $this->assertSoftDeleted('post_comments', ['id' => $id]);
    }

    public function test_comment_reply_is_scoped_to_a_visible_comment_on_the_same_post(): void
    {
        $author = $this->adult();
        $viewer = $this->adult();
        $posts = [];
        foreach (['First gist', 'Second gist'] as $body) {
            $posts[] = $this->postJson(self::POSTS, ['body' => $body, 'visibility' => 'public'], $this->headers($author))
                ->assertCreated()->json('data.id');
        }
        $first = self::POSTS.'/'.$posts[0].'/comments';
        $parent = $this->postJson($first, ['body' => 'Original comment'], $this->headers($author))
            ->assertCreated()->json('data.comment.id');
        $reply = ['body' => 'A direct reply', 'reply_to_comment_id' => $parent];
        $this->postJson(self::POSTS.'/'.$posts[1].'/comments', $reply, $this->headers($viewer))->assertNotFound();
        $this->postJson($first, $reply, $this->headers($viewer))->assertCreated();
        $this->getJson($first, $this->headers($viewer))->assertJsonPath('data.items.0.reply_to.excerpt', 'Original comment');
        $this->deleteJson('/api/v1/comments/'.$parent, [], $this->headers($author))->assertOk();
        $this->getJson($first, $this->headers($viewer))->assertJsonPath('data.items.0.reply_to.available', false)
            ->assertJsonMissingPath('data.items.0.reply_to.excerpt');
        $this->postJson($first, $reply, $this->headers($viewer))->assertNotFound();
    }

    public function test_post_and_comment_reports_are_private_deduplicated_and_do_not_suspend(): void
    {
        $owner = $this->adult();
        $reporter = $this->adult();
        $post = self::POSTS.'/'.$this->makePost($owner);
        $comment = $this->postJson($post.'/comments', ['body' => 'To report'], $this->headers($owner))->json('data.comment.id');
        $headers = $this->headers($reporter);
        foreach ([$post.'/report', '/api/v1/comments/'.$comment.'/report'] as $path) {
            for ($i = 0; $i < 2; $i++) {
                $this->postJson($path, ['reason' => 'spam', 'status' => 'resolved'], $headers)->assertAccepted()
                    ->assertExactJson(['data' => ['received' => true]]);
            }
            $this->getJson($path, $headers)->assertStatus(405);
        }
        $this->assertDatabaseCount('content_reports', 2);
        $this->assertSame(2, DB::table('content_reports')->where('status', 'open')->count());
        $this->assertSame('active', $owner->refresh()->account_status);
        for ($i = 0; $i < 6; $i++) {
            $this->postJson($post.'/report', ['reason' => 'spam'], $headers)->assertAccepted();
        }
        $this->postJson('/api/v1/me/reports', ['target_user_id' => $owner->id, 'reason' => 'spam'], $headers)
            ->assertTooManyRequests();
        $this->patchJson($post, ['visibility' => 'private'], $this->headers($owner))->assertOk();
        $this->travel(1)->minutes();
        $this->postJson($post.'/report', ['reason' => 'spam'], $this->headers($reporter))->assertNotFound();
    }

    public function test_feed_and_comments_paginate_with_scope_bound_cursors_and_without_duplicates(): void
    {
        $author = $this->adult();
        $viewer = $this->adult();
        $old = $this->makePost($author);
        $new = $this->makePost($author);
        $headers = $this->headers($viewer);
        $feed = '/api/v1/feed?per_page=1';
        $first = $this->getJson($feed, $headers)->assertJsonPath('data.items.0.id', $new)->json('data.next_cursor');
        $this->getJson($feed.'&cursor='.rawurlencode($first), $headers)
            ->assertJsonPath('data.items.0.id', $old)->assertJsonPath('data.next_cursor', null);
        $this->getJson($feed.'&scope=following&cursor='.rawurlencode($first), $headers)->assertUnprocessable();
        $this->getJson($feed.'&cursor=invalid', $headers)->assertUnprocessable();
        $path = self::POSTS.'/'.$new.'/comments';
        $one = $this->postJson($path, ['body' => 'First'], $headers)->json('data.comment.id');
        $two = $this->postJson($path, ['body' => 'Second'], $headers)->json('data.comment.id');
        $cursor = $this->getJson($path.'?per_page=1', $headers)->assertJsonPath('data.items.0.id', $two)->json('data.next_cursor');
        $this->getJson($path.'?per_page=1&cursor='.rawurlencode($cursor), $headers)
            ->assertJsonPath('data.items.0.id', $one)->assertJsonPath('data.next_cursor', null);
    }

    public function test_write_budget_and_configurable_length_limits(): void
    {
        config(['feed.body_max' => 4, 'feed.comment_max' => 4]);
        $this->freezeSecond();
        $headers = $this->headers($this->adult());
        $this->postJson(self::POSTS, ['body' => 'Longer'], $headers)->assertUnprocessable();
        $id = $this->postJson(self::POSTS, ['body' => 'Text'], $headers)->assertCreated()->json('data.id');
        $post = self::POSTS.'/'.$id;
        $this->postJson($post.'/comments', ['body' => 'Longer'], $headers)->assertUnprocessable();
        for ($i = 0; $i < 27; $i++) {
            $this->postJson($post.'/like', [], $headers)->assertOk();
        }
        $this->postJson($post.'/like', [], $headers)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertDatabaseCount('post_likes', 1);
    }

    public function test_database_rejects_duplicate_likes_and_reports_for_mismatched_comment_parent(): void
    {
        $actor = $this->adult();
        $post = $this->makePost($actor);
        $other = $this->makePost($actor);
        $comment = DB::table('post_comments')->insertGetId(['post_id' => $other, 'author_id' => $actor->id, 'body' => 'Other']);
        try {
            DB::transaction(fn () => DB::table('content_reports')->insert(['reporter_id' => $actor->id, 'post_id' => $post, 'comment_id' => $comment, 'reason' => 'spam']));
            $this->fail('A report accepted the wrong comment parent.');
        } catch (QueryException $exception) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                $this->assertSame('23503', $exception->getCode());
            } else {
                $this->assertSame(1452, $exception->errorInfo[1]);
            }
        }
        $like = ['post_id' => $post, 'user_id' => $actor->id, 'created_at' => now()];
        DB::table('post_likes')->insert($like);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('post_likes')->insert($like);
    }

    private function makePost(User $user, string $visibility = 'public'): int
    {
        return $this->postJson(self::POSTS, ['body' => 'Hello', 'visibility' => $visibility], $this->headers($user))
            ->assertCreated()->json('data.id');
    }

    private function adult(array $attributes = []): User
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified', ...$attributes]);
    }

    private function headers(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }
}
