<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\IsolatedDatabaseTestCase;

class CommunityFoundationTest extends IsolatedDatabaseTestCase
{
    private const ROOT = '/api/v1/communities';

    public function test_creation_is_pending_until_operator_approval_and_owner_controls_settings(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $headers = $this->headers($owner);
        $id = $this->postJson(self::ROOT, ['name' => 'Reading Club', 'slug' => 'Reading-Club', 'visibility' => 'public', 'status' => 'active', 'owner_id' => $viewer->id], $headers)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.slug', 'reading-club')->json('data.id');
        $path = self::ROOT.'/'.$id;
        $this->postJson(self::ROOT, ['name' => 'Duplicate', 'slug' => 'READING-CLUB'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['slug'], 'error.fields');
        $this->postJson($path.'/leave', [], $headers)->assertConflict();
        $this->postJson($path.'/posts', ['body' => 'Pending'], $headers)->assertNotFound();
        $headers = $this->headers($viewer);
        $this->getJson($path, $headers)->assertNotFound();
        $this->getJson(self::ROOT, $headers)->assertJsonCount(0, 'data.items');
        $this->review($id, 'approve');
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.status', 'active');
        $this->patchJson($path, ['name' => 'Forged'], $headers)->assertNotFound();
        $this->patchJson($path, ['name' => 'Readers', 'status' => 'suspended'], $this->headers($owner))
            ->assertOk()->assertJsonPath('data.name', 'Readers')->assertJsonPath('data.status', 'active');
        $this->assertDatabaseHas('community_moderation_actions', ['community_id' => $id, 'actor_id' => null, 'action' => 'community_approve']);
    }

    public function test_discovery_filters_by_interest_and_literal_name_and_paginates_without_private_leaks(): void
    {
        $owner = $this->adult();
        $viewer = $this->adult();
        $interest = DB::table('interests')->min('id');
        $first = $this->community($owner, 'books-first', ['name' => 'Books First', 'interest_id' => $interest]);
        $second = $this->community($owner, 'books-second', ['name' => 'Books Second', 'interest_id' => $interest]);
        $private = $this->community($owner, 'books-private', ['name' => 'Books Private', 'visibility' => 'private', 'membership_policy' => 'approval']);
        $disabled = $this->community($owner, 'books-suspended', ['name' => 'Books Suspended', 'interest_id' => $interest]);
        $this->review($disabled, 'suspend');
        $headers = $this->headers($viewer);
        $url = self::ROOT.'?search=Books&interest_id='.$interest.'&per_page=1';
        $page = $this->getJson($url, $headers)->assertJsonPath('data.items.0.id', $second)->json('data.next_cursor');
        $this->getJson($url.'&cursor='.rawurlencode($page), $headers)->assertJsonPath('data.items.0.id', $first)->assertJsonPath('data.next_cursor', null);
        $this->getJson(self::ROOT.'?search=Other&cursor='.rawurlencode($page), $headers)->assertUnprocessable();
        $this->getJson(self::ROOT.'?search=%25', $headers)->assertJsonCount(0, 'data.items');
        $this->getJson(self::ROOT.'/'.$private, $headers)->assertNotFound();
        $this->postJson(self::ROOT.'/'.$disabled.'/join', [], $headers)->assertNotFound();
        $this->postJson(self::ROOT.'/'.$disabled.'/posts', ['body' => 'Suspended'], $this->headers($owner))->assertNotFound();
    }

    public function test_private_requests_are_idempotent_and_review_scoped_to_authorized_roles(): void
    {
        $owner = $this->adult();
        $member = $this->adult();
        $rejected = $this->adult();
        $id = $this->community($owner, 'private-members', ['visibility' => 'private', 'membership_policy' => 'approval']);
        $path = self::ROOT.'/'.$id;
        $headers = $this->headers($member);
        $this->getJson($path.'/members', $headers)->assertNotFound();
        $this->postJson($path.'/join', ['role' => 'owner'], $headers)->assertJsonPath('data.status', 'pending');
        $this->postJson($path.'/join', [], $headers)->assertJsonPath('data.status', 'pending');
        $this->getJson($path.'/membership', $headers)->assertExactJson(['data' => ['status' => 'pending', 'role' => null]]);
        $this->getJson($path.'/membership-requests', $headers)->assertNotFound();
        $request = DB::table('community_memberships')->where('user_id', $member->id)->value('id');
        $this->postJson($path.'/membership-requests/'.$request.'/approve', ['reason' => 'Forged'], $headers)->assertNotFound();
        $ownerHeaders = $this->headers($owner);
        $this->getJson($path.'/membership-requests', $ownerHeaders)->assertJsonPath('data.items.0.id', $request);
        $this->postJson($path.'/membership-requests/'.$request.'/approve', ['reason' => 'Reviewed'], $ownerHeaders)->assertNoContent();
        $headers = $this->headers($member);
        $this->getJson($path.'/membership', $headers)->assertJsonPath('data.role', 'member');
        $this->getJson($path.'/members', $headers)->assertJsonCount(2, 'data.items');
        $this->postJson($path.'/join', [], $this->headers($rejected))->assertOk();
        $request = DB::table('community_memberships')->where('user_id', $rejected->id)->value('id');
        $this->postJson($path.'/membership-requests/'.$request.'/reject', ['reason' => 'Reviewed'], $this->headers($owner))->assertNoContent();
        $this->postJson($path.'/join', [], $this->headers($rejected))->assertJsonPath('data.status', 'rejected');
        $headers = $this->headers($member);
        $this->postJson($path.'/leave', [], $headers)->assertNoContent();
        $this->getJson($path, $headers)->assertNotFound();
    }

    public function test_public_membership_roles_removal_and_suspension_are_enforced(): void
    {
        $owner = $this->adult();
        $moderator = $this->adult();
        $member = $this->adult();
        $id = $this->community($owner, 'role-scope');
        $path = self::ROOT.'/'.$id;
        foreach ([$moderator, $member] as $user) {
            $headers = $this->headers($user);
            $this->getJson($path.'/members', $headers)->assertNotFound();
            $this->postJson($path.'/join', [], $headers)->assertJsonPath('data.status', 'active');
            $this->postJson($path.'/join', [], $headers)->assertJsonPath('data.status', 'active');
        }
        $this->assertDatabaseCount('community_memberships', 3);
        $this->postJson($path.'/members/'.$moderator->id.'/promote', ['reason' => 'Appointed'], $this->headers($owner))->assertNoContent();
        $headers = $this->headers($moderator);
        $this->postJson($path.'/members/'.$member->id.'/promote', ['reason' => 'Forged'], $headers)->assertForbidden();
        $this->postJson($path.'/members/'.$owner->id.'/remove', ['reason' => 'Forged'], $headers)->assertNotFound();
        $this->patchJson($path, ['name' => 'Forbidden'], $headers)->assertNotFound();
        $this->postJson($path.'/members/'.$member->id.'/remove', ['reason' => 'Rule violation'], $headers)->assertNoContent();
        $headers = $this->headers($member);
        $this->getJson($path, $headers)->assertNotFound();
        $this->getJson($path.'/posts', $headers)->assertNotFound();
        $this->postJson($path.'/join', [], $headers)->assertNotFound();
        $this->assertDatabaseHas('community_moderation_actions', ['community_id' => $id, 'actor_id' => $moderator->id, 'target_user_id' => $member->id, 'action' => 'member_remove']);
        foreach ([$this->adult(['account_status' => 'suspended']), $this->adult(['age_declaration' => 'underage'])] as $restricted) {
            $this->postJson($path.'/join', [], $this->headers($restricted))->assertForbidden();
        }
    }

    public function test_posts_likes_comments_and_reports_stay_in_their_community_scope(): void
    {
        $owner = $this->adult();
        $member = $this->adult();
        $outsider = $this->adult();
        $id = $this->community($owner, 'posts-scope');
        $second = $this->community($owner, 'other-scope');
        $path = self::ROOT.'/'.$id;
        $ownerHeaders = $this->headers($owner);
        $post = $this->postJson($path.'/posts', ['body' => 'Community news'], $ownerHeaders)->assertCreated()
            ->assertJsonPath('data.community_id', $id)->json('data.id');
        $this->patchJson($path.'/posts/'.$post, ['body' => 'Updated'], $ownerHeaders)->assertOk();
        $headers = $this->headers($outsider);
        $this->getJson($path.'/posts/'.$post, $headers)->assertOk();
        $this->getJson('/api/v1/posts/'.$post, $headers)->assertNotFound();
        $this->getJson(self::ROOT.'/'.$second.'/posts/'.$post, $headers)->assertNotFound();
        $this->getJson('/api/v1/feed', $headers)->assertJsonCount(0, 'data.items');
        $this->postJson($path.'/posts/'.$post.'/like', [], $headers)->assertNotFound();
        $headers = $this->headers($member);
        $this->postJson($path.'/join', [], $headers)->assertOk();
        $this->deleteJson($path.'/posts/'.$post, [], $headers)->assertNotFound();
        $this->postJson($path.'/posts/'.$post.'/like', [], $headers)->assertJsonPath('data.like_count', 1);
        $this->postJson($path.'/posts/'.$post.'/like', [], $headers)->assertJsonPath('data.like_count', 1);
        $this->deleteJson($path.'/posts/'.$post.'/like', [], $headers)->assertJsonPath('data.like_count', 0);
        $comment = $this->postJson($path.'/posts/'.$post.'/comments', ['body' => 'Comment'], $headers)
            ->assertCreated()->json('data.comment.id');
        $this->patchJson($path.'/comments/'.$comment, ['body' => 'Edited'], $headers)->assertJsonPath('data.comment.body', 'Edited');
        $this->patchJson('/api/v1/comments/'.$comment, ['body' => 'Cross-context'], $headers)->assertNotFound();
        $headers = $this->headers($outsider);
        foreach ([$path.'/report', $path.'/posts/'.$post.'/report', $path.'/comments/'.$comment.'/report'] as $report) {
            $this->postJson($report, ['reason' => 'spam'], $headers)->assertAccepted();
            $this->postJson($report, ['reason' => 'spam'], $headers)->assertAccepted();
        }
        $this->assertDatabaseCount('community_reports', 1);
        $this->assertDatabaseCount('content_reports', 2);
        $this->assertSame('active', $owner->refresh()->account_status);
        $headers = $this->headers($member);
        $this->deleteJson($path.'/comments/'.$comment, [], $headers)->assertJsonPath('data.comment_count', 0);
        $this->deleteJson($path.'/posts/'.$post, [], $this->headers($owner))->assertNoContent();
        $this->getJson($path.'/posts', $this->headers($outsider))->assertJsonCount(0, 'data.items');
    }

    public function test_moderation_is_scoped_audited_and_blocked_authors_are_hidden(): void
    {
        $owner = $this->adult();
        $moderator = $this->adult();
        $member = $this->adult();
        $id = $this->community($owner, 'moderation-scope');
        $other = $this->community($owner, 'moderation-other');
        $path = self::ROOT.'/'.$id;
        foreach ([$moderator, $member] as $user) {
            $this->postJson($path.'/join', [], $this->headers($user))->assertOk();
        }
        $headers = $this->headers($owner);
        $this->postJson($path.'/members/'.$moderator->id.'/promote', ['reason' => 'Appointed'], $headers)->assertNoContent();
        $ownerPost = $this->postJson($path.'/posts', ['body' => 'Owner'], $headers)->json('data.id');
        $headers = $this->headers($member);
        $post = $this->postJson($path.'/posts', ['body' => 'Member'], $headers)->json('data.id');
        $comment = $this->postJson($path.'/posts/'.$post.'/comments', ['body' => 'Member comment'], $headers)->json('data.comment.id');
        $this->postJson($path.'/posts/'.$post.'/moderate', ['reason' => 'Forged'], $headers)->assertForbidden();
        $headers = $this->headers($moderator);
        $this->postJson($path.'/posts/'.$ownerPost.'/moderate', ['reason' => 'Forbidden'], $headers)->assertForbidden();
        $this->postJson(self::ROOT.'/'.$other.'/posts/'.$post.'/moderate', ['reason' => 'Wrong community'], $this->headers($owner))->assertNotFound();
        $headers = $this->headers($moderator);
        $this->postJson($path.'/posts/'.$post.'/comments/'.$comment.'/moderate', ['reason' => 'Removed under rules'], $headers)->assertNoContent();
        $this->putJson('/api/v1/users/'.$member->id.'/block', [], $headers)->assertNoContent();
        $this->getJson($path.'/posts/'.$post, $headers)->assertNotFound();
        $this->getJson($path.'/posts', $headers)->assertJsonCount(1, 'data.items');
        $this->postJson($path.'/posts/'.$post.'/moderate', ['reason' => 'Rule violation'], $headers)->assertNoContent();
        $this->assertSoftDeleted('posts', ['id' => $post]);
        $this->assertSoftDeleted('post_comments', ['id' => $comment]);
        $this->assertDatabaseHas('community_moderation_actions', ['actor_id' => $moderator->id, 'target_user_id' => $member->id, 'post_id' => $post, 'action' => 'post_removed']);
        $this->putJson('/api/v1/users/'.$owner->id.'/block', [], $headers)->assertNoContent();
        $this->getJson($path, $headers)->assertNotFound();
    }

    public function test_private_cover_and_post_media_follow_live_membership_and_context(): void
    {
        Storage::fake('feed_media');
        $owner = $this->adult();
        $viewer = $this->adult();
        $id = $this->community($owner, 'private-media', ['visibility' => 'private', 'membership_policy' => 'approval']);
        $path = self::ROOT.'/'.$id;
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
        $headers = [...$this->headers($owner), 'Accept' => 'application/json'];
        $cover = $this->post($path.'/cover', ['image' => UploadedFile::fake()->createWithContent('cover.png', $png)], $headers);
        if (! extension_loaded('gd')) {
            $cover->assertServiceUnavailable();

            return;
        }
        $cover->assertOk()->assertJsonPath('data.cover_path', $path.'/cover')->assertJsonMissingPath('data.cover_key');
        $response = $this->post($path.'/posts', ['images' => [UploadedFile::fake()->createWithContent('post.png', $png)]], $headers)->assertCreated();
        $media = $response->json('data.images.0.path');
        $headers = $this->headers($viewer);
        $this->getJson($path.'/cover', $headers)->assertNotFound();
        $this->getJson($media, $headers)->assertNotFound();
        $this->postJson($path.'/join', [], $headers)->assertOk();
        $membership = DB::table('community_memberships')->where('user_id', $viewer->id)->value('id');
        $this->postJson($path.'/membership-requests/'.$membership.'/approve', ['reason' => 'Reviewed'], $this->headers($owner))->assertNoContent();
        $headers = $this->headers($viewer);
        $this->get($path.'/cover', $headers)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($media, $headers)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson(str_replace($path, '/api/v1', $media), $headers)->assertNotFound();
        $this->postJson($path.'/members/'.$viewer->id.'/remove', ['reason' => 'Removed'], $this->headers($owner))->assertNoContent();
        $headers = $this->headers($viewer);
        $this->getJson($media, $headers)->assertNotFound();
        $this->getJson($path.'/cover', $headers)->assertNotFound();
    }

    public function test_database_rejects_duplicate_memberships(): void
    {
        $owner = $this->adult();
        $id = $this->community($owner, 'unique-member');
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('community_memberships')->insert(['community_id' => $id, 'user_id' => $owner->id]);
    }

    private function community(User $owner, string $slug, array $settings = []): int
    {
        $id = $this->postJson(self::ROOT, ['name' => $slug, 'slug' => $slug, 'visibility' => 'public', 'membership_policy' => 'open', ...$settings], $this->headers($owner))
            ->assertCreated()->json('data.id');
        $this->review($id, 'approve');

        return $id;
    }

    private function review(int $id, string $decision): void
    {
        $this->artisan('communities:review', ['community' => $id, 'decision' => $decision, '--reason' => 'Test review'])->assertSuccessful();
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
