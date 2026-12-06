<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Messaging\ConversationChanged;
use App\Modules\Messaging\ConversationTyping;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\IsolatedDatabaseTestCase;

class PrivateMessagingTest extends IsolatedDatabaseTestCase
{
    private const ROOT = '/api/v1/conversations';

    public function test_flag_and_current_connection_are_required_and_creation_is_idempotent(): void
    {
        config(['messaging.enabled' => false]);
        $a = $this->adult();
        $b = $this->adult();
        $input = ['peer_id' => $b->id];
        $this->postJson(self::ROOT, $input)->assertUnauthorized();
        $headers = $this->headers($a);
        $this->postJson(self::ROOT, $input, $headers)->assertNotFound();
        config(['messaging.enabled' => true]);
        $pair = ['lower_user_id' => $a->id, 'higher_user_id' => $b->id];
        DB::table('follows')->insert(['follower_id' => $a->id, 'followed_id' => $b->id, 'created_at' => now()]);
        DB::table('dating_matches')->insert([...$pair, 'matched_at' => now()]);
        $this->postJson(self::ROOT, $input, $headers)->assertNotFound();
        $this->postJson(self::ROOT, ['peer_id' => $a->id], $headers)->assertUnprocessable();
        $b->profile()->create([
            'display_name' => 'Dating test peer',
            'username' => 'private_chat_peer',
            'bio' => 'Private biography',
            'visibility' => 'private',
        ]);
        $this->connect($a, $b);
        $id = $this->postJson(self::ROOT, $input, $headers)->assertCreated()
            ->assertJsonPath('data.peer_id', $b->id)->assertJsonPath('data.peer_display_name', 'Dating test peer')->json('data.id');
        $this->getJson(self::ROOT.'/'.$id, $headers)->assertOk()
            ->assertJsonPath('data.peer_display_name', 'Dating test peer')
            ->assertJsonPath('data.text_max', config('messaging.text_max'))
            ->assertJsonMissingPath('data.username')
            ->assertJsonMissingPath('data.bio')
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.photo');
        $this->getJson('/api/v1/me/conversations', $headers)->assertOk()
            ->assertJsonPath('data.items.0.peer_display_name', 'Dating test peer');
        $this->getJson('/api/v1/profiles/private_chat_peer', $headers)->assertNotFound();
        $this->postJson(self::ROOT, ['peer_id' => $a->id], $this->headers($b))->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('private_conversations', 1);
        $this->assertDatabaseCount('private_conversation_participants', 2);
        $this->getJson(self::ROOT.'/'.$id, $this->headers($this->adult()))->assertNotFound();
    }

    public function test_inbox_search_scopes_cursors_and_keeps_private_usernames_hidden(): void
    {
        config(['messaging.enabled' => true]);
        $viewer = $this->adult();
        $first = $this->adult();
        $second = $this->adult();
        $first->profile()->create(['display_name' => 'Ada One', 'username' => 'private_ada']);
        $public = $second->profile()->create([
            'display_name' => 'Ada Two', 'username' => 'public_ada', 'visibility' => 'public',
        ]);
        $public->photo()->create(['mime_type' => 'image/jpeg', 'width' => 1, 'height' => 1, 'size_bytes' => 5, 'contents' => 'photo']);
        $this->conversation($viewer, $first);
        $this->conversation($viewer, $second);
        $inbox = '/api/v1/me/conversations';
        $headers = $this->headers($viewer);
        $page = $this->getJson($inbox.'?search=ada&per_page=1', $headers)->assertOk()->assertJsonCount(1, 'data.items');
        $cursor = rawurlencode($page->json('data.next_cursor'));
        $this->getJson($inbox.'?search=one&cursor='.$cursor, $headers)->assertUnprocessable();
        $this->getJson($inbox.'?search=ada&cursor='.$cursor, $headers)->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson($inbox.'?search=%40private_ada', $headers)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($inbox.'?search=%40public_ada', $headers)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.peer_photo_path', '/api/v1/profiles/public_ada/photo');
        $this->getJson($inbox.'?search=%25', $headers)->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_history_only_exposes_action_metadata_for_a_current_pending_invitation(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $conversation = self::ROOT.'/'.$this->conversation($a, $b);
        $game = $this->postJson($conversation.'/games', [
            'kind' => 'guess-my-answer', 'request_id' => (string) Str::uuid(),
        ], $this->headers($a))->assertOk()->json('data.game.id');
        $history = $conversation.'/messages';
        $this->getJson($history, $this->headers($a))->assertOk()
            ->assertJsonPath('data.items.0.game_invitation.invited_by_you', true);
        $this->getJson($history, $this->headers($b))->assertOk()
            ->assertJsonPath('data.items.0.game_invitation.id', $game)
            ->assertJsonPath('data.items.0.game_invitation.invited_by_you', false)
            ->assertJsonMissingPath('data.items.0.game_invitation.prompt')
            ->assertJsonMissingPath('data.items.0.game_invitation.state');
        $this->postJson($conversation.'/games/'.$game.'/actions', [
            'action' => 'decline', 'request_id' => (string) Str::uuid(), 'revision' => 0, 'round' => 1,
        ], $this->headers($b))->assertOk();
        $this->getJson($history, $this->headers($b))->assertOk()
            ->assertJsonMissingPath('data.items.0.game_invitation');
    }

    public function test_text_validation_idempotent_send_tombstones_and_history(): void
    {
        config(['messaging.enabled' => true, 'messaging.text_max' => 10]);
        $a = $this->adult();
        $b = $this->adult();
        $id = $this->conversation($a, $b);
        $url = self::ROOT.'/'.$id.'/messages';
        $headers = $this->headers($a);
        $payload = $this->payload('First');
        $this->postJson($url, [...$payload, 'type' => 'voice'], $headers)->assertUnprocessable();
        $this->postJson($url, [...$payload, 'body' => ' '], $headers)->assertUnprocessable();
        $this->postJson($url, [...$payload, 'body' => str_repeat('x', 11)], $headers)->assertUnprocessable();
        $first = $this->postJson($url, [...$payload, 'sender_id' => $b->id], $headers)->assertCreated()
            ->assertJsonPath('data.message.sender_id', $a->id)->json('data.message.id');
        $second = $this->postJson($url, $this->payload('Second'), $headers)->assertCreated()->json('data.message.id');
        $this->getJson('/api/v1/me/conversations', $headers)
            ->assertJsonPath('data.items.0.preview.text', 'Second')
            ->assertJsonPath('data.items.0.preview.outgoing', true);
        $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('data.message.id', $first);
        $this->postJson($url, [...$payload, 'body' => 'Other'], $headers)->assertConflict();
        $cursor = $this->getJson($url.'?per_page=1', $headers)->assertJsonPath('data.items.0.id', $second)->json('data.next_cursor');
        $this->getJson($url.'?cursor='.rawurlencode($cursor), $headers)->assertJsonPath('data.items.0.id', $first);
        $this->getJson($url.'?per_page=1&after_id='.$first, $headers)->assertJsonPath('data.next_after_id', $second)->assertJsonPath('data.has_more', false);
        $this->deleteJson($url.'/'.$first, [], $this->headers($b))->assertNotFound();
        $this->deleteJson($url.'/'.$first, [], $this->headers($a))->assertNoContent();
        $this->getJson($url.'?after_id=0', $this->headers($b))->assertJsonPath('data.items.0.deleted', true)
            ->assertJsonPath('data.items.0.body', null)->assertJsonMissingPath('data.items.0.client_message_id');
        $this->postJson($url, $payload, $this->headers($a))->assertConflict();
        $this->assertDatabaseCount('private_messages', 2);
        $this->deleteJson($url.'/'.$second, [], $this->headers($a))->assertNoContent();
        $this->getJson('/api/v1/me/conversations', $this->headers($b))
            ->assertJsonPath('data.items.0.preview', null);
    }

    public function test_replies_are_conversation_scoped_idempotent_and_redacted_after_deletion(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b).'/messages';
        $otherUrl = self::ROOT.'/'.$this->conversation($b, $this->adult()).'/messages';
        $parent = $this->postJson($url, $this->payload('Original'), $this->headers($a))
            ->assertCreated()->json('data.message.id');
        $payload = [...$this->payload('A reply'), 'reply_to_message_id' => $parent];
        $this->postJson($otherUrl, $payload, $this->headers($b))->assertNotFound();
        $reply = $this->postJson($url, $payload, $this->headers($b))->assertCreated()
            ->assertJsonPath('data.message.reply_to.preview', 'Original')->json('data.message.id');
        $this->postJson($url, $payload, $this->headers($b))->assertOk()->assertJsonPath('data.message.id', $reply);
        $this->postJson($url, [...$payload, 'reply_to_message_id' => null], $this->headers($b))->assertConflict();
        $this->getJson($url, $this->headers($a))->assertJsonPath('data.items.0.reply_to.id', $parent);
        $this->deleteJson($url.'/'.$parent, [], $this->headers($a))->assertNoContent();
        $this->getJson($url, $this->headers($b))->assertJsonPath('data.items.0.reply_to.type', 'unavailable')
            ->assertJsonPath('data.items.0.reply_to.preview', null);
        $this->postJson($url, [...$this->payload(), 'reply_to_message_id' => $parent], $this->headers($b))->assertNotFound();
    }

    public function test_delete_chat_clears_only_the_requesting_participants_history(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $outsider = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b);
        $messages = $url.'/messages';
        $original = $this->postJson($messages, $this->payload('Original'), $this->headers($b))
            ->assertCreated()->json('data.message.id');
        $clear = ['through_message_id' => $original];
        $this->deleteJson($url, [], $this->headers($a))->assertUnprocessable();
        $this->deleteJson($url, $clear, $this->headers($outsider))->assertNotFound();
        $this->deleteJson($url, $clear, $this->headers($a))->assertNoContent();
        $this->getJson('/api/v1/me/conversations', $this->headers($a))->assertJsonCount(0, 'data.items');
        $this->getJson($messages.'?after_id=0', $this->headers($a))->assertJsonCount(0, 'data.items');
        $this->getJson($messages, $this->headers($b))->assertJsonPath('data.items.0.body', 'Original');
        $reply = [...$this->payload('New reply'), 'reply_to_message_id' => $original];
        $this->postJson($messages, $reply, $this->headers($a))->assertNotFound();
        $this->postJson($messages, $reply, $this->headers($b))->assertCreated();
        $this->deleteJson($url, $clear, $this->headers($a))->assertNoContent();
        $this->getJson('/api/v1/me/conversations', $this->headers($a))->assertJsonCount(1, 'data.items');
        $this->getJson($messages, $this->headers($a))->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.reply_to.preview', null);
        $this->getJson($messages, $this->headers($b))->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.reply_to.preview', 'Original');
    }

    public function test_curated_topics_use_conversation_permissions_and_idempotent_messages(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b).'/topics';
        $this->getJson($url, $this->headers($this->adult()))->assertNotFound();
        $topics = $this->getJson($url, $this->headers($a))->assertOk()->assertJsonCount(7, 'data.items')
            ->json('data.items.0.topics');
        $payload = ['client_message_id' => $this->payload()['client_message_id'], 'topic_id' => $topics[0]['id']];
        $first = $this->postJson($url, $payload, $this->headers($a))->assertCreated()
            ->assertJsonPath('data.message.body', $topics[0]['question'])->assertJsonPath('data.message.activity', 'topic')
            ->json('data.message.id');
        $this->postJson($url, $payload, $this->headers($a))->assertOk()->assertJsonPath('data.message.id', $first);
        $this->postJson($url, [...$payload, 'topic_id' => $topics[1]['id']], $this->headers($a))->assertConflict();
        $this->getJson(str_replace('/topics', '/messages', $url), $this->headers($b))->assertJsonPath('data.items.0.activity', 'topic');
    }

    public function test_shared_gist_and_collection_recheck_visibility_and_connection(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b);
        $post = $this->postJson('/api/v1/posts', ['body' => 'A shared story'], $this->headers($a))->assertCreated()->json('data.id');
        $payload = ['post_id' => $post, 'client_message_id' => $this->payload()['client_message_id'], 'body' => 'Read this'];
        $this->postJson($url.'/shared-gists', $payload, $this->headers($a))->assertNotFound();
        $this->patchJson('/api/v1/posts/'.$post, ['visibility' => 'public'], $this->headers($a))->assertOk();
        $message = $this->postJson($url.'/shared-gists', $payload, $this->headers($a))->assertCreated()
            ->assertJsonPath('data.message.gist.body', 'A shared story')->json('data.message.id');
        $this->postJson($url.'/shared-gists', $payload, $this->headers($a))->assertOk()->assertJsonPath('data.message.id', $message);
        $this->putJson($url.'/saved-gists/messages/'.$message, [], $this->headers($b))->assertNoContent();
        $this->putJson($url.'/saved-gists/messages/'.$message, [], $this->headers($a))->assertNoContent();
        $saved = $this->getJson($url.'/saved-gists', $this->headers($b))->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.saved_by', 'You')->json('data.items.0.id');
        $this->deleteJson($url, ['through_message_id' => $message], $this->headers($b))->assertNoContent();
        $this->getJson($url.'/saved-gists', $this->headers($b))->assertJsonPath('data.items.0.gist.id', $post);
        $this->patchJson('/api/v1/posts/'.$post, ['visibility' => 'private'], $this->headers($a))->assertOk();
        $this->getJson($url.'/saved-gists', $this->headers($b))->assertJsonPath('data.items.0.gist', null);
        $this->deleteJson($url.'/saved-gists/'.$saved, [], $this->headers($a))->assertNoContent();
        $this->getJson($url.'/saved-gists', $this->headers($b))->assertJsonCount(0, 'data.items');
        $this->putJson('/api/v1/users/'.$b->id.'/block', [], $this->headers($a))->assertNoContent();
        $this->getJson($url.'/saved-gists', $this->headers($b))->assertNotFound();
    }

    public function test_game_consent_and_guess_submissions_use_authorized_private_rounds(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $url = self::ROOT.'/'.$this->conversation($a, $b).'/games';
        $invite = ['kind' => 'guess-my-answer', 'request_id' => $this->payload()['client_message_id']];
        $id = $this->postJson($url, $invite, $this->headers($a))->assertOk()->assertJsonPath('data.game.status', 'pending')->json('data.game.id');
        $this->postJson($url, $invite, $this->headers($a))->assertOk()->assertJsonPath('data.game.id', $id);
        $this->postJson($url, [...$invite, 'request_id' => $this->payload()['client_message_id']], $this->headers($b))->assertConflict();
        $action = $url.'/'.$id.'/actions';
        $accept = ['action' => 'accept', 'round' => 1, 'revision' => 0, 'request_id' => $this->payload()['client_message_id']];
        $this->postJson($action, $accept, $this->headers($a))->assertForbidden();
        $this->postJson($action, $accept, $this->headers($b))->assertOk()->assertJsonPath('data.game.status', 'active');
        $one = ['action' => 'submit', 'round' => 1, 'revision' => 1, 'answer' => 0, 'prediction' => 1,
            'request_id' => $this->payload()['client_message_id']];
        $this->postJson($action, $one, $this->headers($a))->assertOk()->assertJsonPath('data.game.revealed', false);
        $this->getJson($url, $this->headers($b))->assertOk()->assertJsonPath('data.game.peer', null)->assertJsonPath('data.game.you', null);
        $this->postJson($action, [...$one, 'request_id' => $this->payload()['client_message_id']], $this->headers($a))->assertConflict();
        $two = [...$one, 'answer' => 1, 'prediction' => 2, 'request_id' => $this->payload()['client_message_id']];
        $this->postJson($action, $two, $this->headers($b))->assertOk()->assertJsonPath('data.game.revealed', true)
            ->assertJsonPath('data.game.score.you', 0)->assertJsonPath('data.game.score.peer', 1);
        $this->postJson($action, $two, $this->headers($b))->assertOk()->assertJsonPath('data.game.score.peer', 1);
        $revision = 3;
        foreach ([2, 3] as $round) {
            $this->postJson($action, [
                'action' => 'next', 'round' => $round - 1, 'revision' => $revision++,
                'request_id' => $this->payload()['client_message_id'],
            ], $this->headers($a))->assertOk()->assertJsonPath('data.game.round', $round);
            foreach ([[$a, $one], [$b, $two]] as [$participant, $submission]) {
                $this->postJson($action, [
                    ...$submission, 'round' => $round, 'revision' => $revision++,
                    'request_id' => $this->payload()['client_message_id'],
                ], $this->headers($participant))->assertOk();
            }
        }
        $this->postJson($action, [
            'action' => 'next', 'round' => 3, 'revision' => $revision,
            'request_id' => $this->payload()['client_message_id'],
        ], $this->headers($a))->assertOk()->assertJsonPath('data.game.status', 'completed')
            ->assertJsonPath('data.game.score.you', 3)->assertJsonPath('data.game.score.peer', 0);
        $this->postJson($url, [...$invite, 'request_id' => $this->payload()['client_message_id']], $this->headers($b))
            ->assertOk()->assertJsonPath('data.game.status', 'pending');
        $this->getJson($url, $this->headers($this->adult()))->assertNotFound();
        $this->deleteJson('/api/v1/users/'.$b->id.'/connection', [], $this->headers($a))->assertNoContent();
        $this->getJson($url, $this->headers($b))->assertNotFound();
        $this->connect($a, $b);
        $this->getJson($url, $this->headers($b))->assertOk()->assertJsonPath('data.game', null);
        $this->postJson($action, $two, $this->headers($b))->assertNotFound();
    }

    public function test_private_community_shares_and_target_search_respect_current_access(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $b->profile()->create(['username' => 'amina_reader', 'display_name' => 'Amina', 'visibility' => 'public']);
        $url = self::ROOT.'/'.$this->conversation($a, $b);
        $this->getJson('/api/v1/me/chat-share-targets?search=%40amina', $this->headers($a))
            ->assertOk()->assertJsonPath('data.items.0.user_id', $b->id)->assertJsonMissingPath('data.items.0.email');
        $community = DB::table('communities')->insertGetId([
            'owner_id' => $a->id, 'name' => 'Readers', 'slug' => 'private-readers',
            'visibility' => 'private', 'status' => 'active',
        ]);
        DB::table('community_memberships')->insert([
            'community_id' => $community, 'user_id' => $a->id, 'role' => 'owner', 'status' => 'active',
        ]);
        $post = DB::table('posts')->insertGetId(['community_id' => $community, 'author_id' => $a->id, 'body' => 'Private community post']);
        $photo = DB::table('post_media')->insertGetId([
            'post_id' => $post, 'object_key' => 'fixture-community-chat-photo', 'width' => 32, 'height' => 32, 'size_bytes' => 128,
        ]);
        $payload = ['post_id' => $post, 'client_message_id' => $this->payload()['client_message_id']];
        $this->getJson($url.'/share-communities', $this->headers($a))->assertJsonCount(0, 'data.items');
        $this->postJson($url.'/shared-gists', $payload, $this->headers($a))->assertNotFound();
        DB::table('community_memberships')->insert([
            'community_id' => $community, 'user_id' => $b->id, 'role' => 'member', 'status' => 'active',
        ]);
        $this->getJson($url.'/share-communities', $this->headers($a))->assertJsonPath('data.items.0.id', $community);
        $this->postJson($url.'/shared-gists', $payload, $this->headers($a))->assertCreated()
            ->assertJsonPath('data.message.gist.community_id', $community)
            ->assertJsonPath('data.message.gist.images.0.path', '/api/v1/communities/'.$community.'/posts/'.$post.'/media/'.$photo);
        DB::table('community_memberships')->where('community_id', $community)->where('user_id', $b->id)->delete();
        $this->getJson($url.'/messages', $this->headers($b))->assertJsonPath('data.items.0.gist', null);
    }

    public function test_push_notice_resolves_only_for_the_current_authorized_game_recipient(): void
    {
        config(['messaging.enabled' => true, 'communications.notifications_enabled' => true]);
        $sender = $this->adult();
        $peer = $this->adult();
        $conversation = $this->conversation($sender, $peer);
        $url = self::ROOT.'/'.$conversation.'/games';
        $game = $this->postJson($url, [
            'kind' => 'truth-or-dare', 'request_id' => $this->payload()['client_message_id'],
        ], $this->headers($sender))->assertOk()->json('data.game.id');
        $notice = DB::table('in_app_notifications')->where('user_id', $peer->id)->value('id');
        $open = '/api/v1/me/notifications/'.$notice.'/read';
        $this->putJson($open, [], $this->headers($sender))->assertNotFound();
        $this->putJson($open, [], $this->headers($peer))->assertOk()
            ->assertJsonPath('data.path', self::ROOT.'/'.$conversation.'/messages')
            ->assertJsonPath('data.game_id', $game)
            ->assertJsonMissingPath('data.body');
        $this->postJson($url.'/'.$game.'/actions', [
            'action' => 'cancel', 'round' => 1, 'revision' => 0,
            'request_id' => $this->payload()['client_message_id'],
        ], $this->headers($sender))->assertOk();
        $this->putJson($open, [], $this->headers($peer))->assertOk()->assertJsonMissingPath('data.game_id');
        $this->putJson('/api/v1/users/'.$peer->id.'/block', [], $this->headers($sender))->assertNoContent();
        $this->putJson($open, [], $this->headers($peer))->assertNotFound();
    }

    public function test_game_prompts_do_not_repeat_across_replays_and_match_for_both_players(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $conversation = self::ROOT.'/'.$this->conversation($a, $b);
        $seen = [];

        for ($replay = 0; $replay < 5; $replay++) {
            $id = $this->postJson($conversation.'/games', [
                'kind' => 'guess-my-answer', 'request_id' => $this->payload()['client_message_id'],
            ], $this->headers($a))->assertOk()->json('data.game.id');
            $url = $conversation.'/games/'.$id.'/actions';
            $accepted = $this->postJson($url, [
                'action' => 'accept', 'round' => 1, 'revision' => 0,
                'request_id' => $this->payload()['client_message_id'],
            ], $this->headers($b))->assertOk()->assertJsonPath('data.game.rounds', 3);
            $prompt = $accepted->json('data.game.prompt');
            $this->assertIsString($prompt);
            $this->assertNotContains($prompt, $seen);
            $seen[] = $prompt;
            $this->getJson($conversation.'/games', $this->headers($a))->assertOk()
                ->assertJsonPath('data.game.prompt', $prompt);
            $this->postJson($url, [
                'action' => 'end', 'round' => 1, 'revision' => 1,
                'request_id' => $this->payload()['client_message_id'],
            ], $this->headers($a))->assertOk();
        }
    }

    public function test_truth_or_dare_alternates_turns_and_records_voluntary_answers_in_chat(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $conversation = self::ROOT.'/'.$this->conversation($a, $b);
        foreach (['decline' => $b, 'cancel' => $a] as $action => $actor) {
            $pending = $this->postJson($conversation.'/games', [
                'kind' => 'truth-or-dare', 'request_id' => $this->payload()['client_message_id'],
            ], $this->headers($a))->assertOk()->json('data.game.id');
            $this->postJson($conversation.'/games/'.$pending.'/actions', [
                'action' => $action, 'round' => 1, 'revision' => 0, 'request_id' => $this->payload()['client_message_id'],
            ], $this->headers($actor))->assertOk()
                ->assertJsonPath('data.game.status', $action === 'decline' ? 'declined' : 'cancelled');
        }
        $id = $this->postJson($conversation.'/games', [
            'kind' => 'truth-or-dare', 'request_id' => $this->payload()['client_message_id'],
        ], $this->headers($a))->assertOk()->json('data.game.id');
        $url = $conversation.'/games/'.$id.'/actions';
        $command = fn (string $action, int $revision, int $round = 1): array => [
            'action' => $action, 'revision' => $revision, 'round' => $round, 'request_id' => $this->payload()['client_message_id'],
        ];
        $this->postJson($url, $command('accept', 0), $this->headers($b))->assertOk();
        $this->postJson($url, $command('truth', 1), $this->headers($b))->assertForbidden();
        $this->postJson($url, $command('truth', 1), $this->headers($a))->assertOk()->assertJsonPath('data.game.choice', 'truth');
        $answer = [...$command('answer', 2), 'text' => 'A warm meal'];
        $this->postJson($url, $answer, $this->headers($a))->assertOk()->assertJsonPath('data.game.round', 2);
        $this->postJson($url, $answer, $this->headers($a))->assertOk()->assertJsonPath('data.game.round', 2);
        $this->getJson($conversation.'/messages', $this->headers($b))->assertJsonCount(4, 'data.items')
            ->assertJsonPath('data.items.0.body', 'A warm meal');
        $this->postJson($url, $command('skip', 3, 2), $this->headers($b))->assertOk()->assertJsonPath('data.game.round', 3);
        $this->postJson($url, $command('end', 4, 3), $this->headers($b))->assertOk()->assertJsonPath('data.game.status', 'ended');
    }

    public function test_receipts_are_monotonic_and_preferences_are_per_account(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $id = $this->conversation($a, $b);
        $base = self::ROOT.'/'.$id;
        $headers = $this->headers($a);
        $first = $this->postJson($base.'/messages', $this->payload('First'), $headers)->json('data.message.id');
        $second = $this->postJson($base.'/messages', $this->payload('Second'), $headers)->json('data.message.id');
        $this->putJson($base.'/read', ['message_id' => $first], $headers)->assertNotFound();
        $headers = $this->headers($b);
        $this->getJson($base, $headers)->assertJsonPath('data.unread_count', 2)->assertJsonPath('data.receipts.last_delivered_id', null);
        $this->putJson($base.'/delivered', ['message_id' => $second], $headers)->assertJsonPath('data.last_delivered_id', $second)
            ->assertJsonPath('data.last_read_id', null);
        $this->putJson($base.'/read', ['message_id' => $second], $headers)->assertJsonPath('data.last_read_id', $second);
        $this->putJson($base.'/read', ['message_id' => $first], $headers)->assertJsonPath('data.last_read_id', $second);
        $this->putJson($base.'/delivered', ['message_id' => 999999999], $headers)->assertNotFound();
        $this->putJson($base.'/archive', ['archived' => true], $headers)->assertJsonPath('data.archived', true);
        $this->putJson($base.'/mute', ['muted' => true], $headers)->assertJsonPath('data.muted', true);
        $this->getJson('/api/v1/me/conversations', $headers)->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/me/conversations?archived=1', $headers)->assertJsonPath('data.items.0.unread_count', 0);
        $headers = $this->headers($a);
        $this->getJson($base, $headers)->assertJsonPath('data.archived', false)->assertJsonPath('data.muted', false)
            ->assertJsonPath('data.receipts.peer_read_id', $second);
        $this->postJson($base.'/messages', $this->payload(), $headers)->assertCreated();
    }

    public function test_connection_removal_and_block_revoke_content_but_keep_confidential_reporting(): void
    {
        config(['messaging.enabled' => true]);
        $a = $this->adult();
        $b = $this->adult();
        $id = $this->conversation($a, $b);
        $base = self::ROOT.'/'.$id;
        $headers = $this->headers($a);
        $message = $this->postJson($base.'/messages', $this->payload(), $headers)->json('data.message.id');
        $this->deleteJson('/api/v1/users/'.$b->id.'/connection', [], $headers)->assertNoContent();
        $headers = $this->headers($b);
        $this->getJson($base.'/messages', $headers)->assertNotFound();
        $this->putJson($base.'/read', ['message_id' => $message], $headers)->assertNotFound();
        $this->getJson('/api/v1/me/conversations', $headers)->assertJsonCount(0, 'data.items');
        $report = $base.'/messages/'.$message.'/report';
        foreach (range(1, 2) as $attempt) {
            $this->postJson($report, ['reason' => 'spam'], $headers)->assertAccepted()->assertExactJson(['data' => ['received' => true]]);
        }
        $this->postJson($report, ['reason' => 'spam'], $this->headers($this->adult()))->assertAccepted();
        $this->assertDatabaseCount('private_message_reports', 1);
        $this->assertSame('active', $a->refresh()->account_status);
        $this->connect($a, $b);
        $this->getJson($base, $this->headers($b))->assertOk();
        $headers = $this->headers($a);
        $this->putJson('/api/v1/users/'.$b->id.'/block', [], $headers)->assertNoContent();
        $this->deleteJson('/api/v1/users/'.$b->id.'/block', [], $headers)->assertNoContent();
        $this->postJson($base.'/messages', $this->payload(), $headers)->assertNotFound();
        $this->assertDatabaseCount('private_messages', 1);
        $b->profile()->create(['allow_connection_requests' => true]);
        $this->putJson('/api/v1/users/'.$b->id.'/connection', [], $headers)->assertSuccessful();
        $this->getJson($base.'/messages', $headers)->assertNotFound();
        $this->postJson('/api/v1/users/'.$a->id.'/connection/accept', [], $this->headers($b))->assertNoContent();
        foreach ([$a, $b] as $participant) {
            $this->getJson($base.'/messages', $this->headers($participant))
                ->assertOk()->assertJsonPath('data.items.0.id', $message);
        }
    }

    public function test_inbox_cursor_and_channel_scope_enforce_privacy_and_eligibility(): void
    {
        config([
            'messaging.enabled' => true, 'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $a = $this->adult();
        $b = $this->adult();
        $first = $this->conversation($a, $b);
        $second = $this->conversation($a, $this->adult());
        $headers = $this->headers($a);
        $page = '/api/v1/me/conversations?per_page=1';
        $cursor = $this->getJson($page, $headers)->assertJsonPath('data.items.0.id', $second)->json('data.next_cursor');
        $this->getJson($page.'&cursor='.rawurlencode($cursor), $headers)->assertJsonPath('data.items.0.id', $first);
        $channel = 'private-messaging.users.'.$a->id;
        $this->getJson('/api/v1/me/status', $headers)->assertOk()->assertJsonMissingPath('data.messaging_channel');
        config(['messaging.realtime' => true]);
        $this->getJson('/api/v1/me/status', $headers)->assertOk()->assertJsonPath('data.messaging_channel', $channel);
        config(['messaging.realtime' => false]);
        $auth = '/api/v1/messaging/broadcasting/auth';
        $sign = ['socket_id' => '123.456', 'channel_name' => $channel];
        $hash = hash_hmac('sha256', '123.456:'.$channel, 'test-secret');
        $this->postJson($auth, $sign, $headers)->assertExactJson(['auth' => 'test-key:'.$hash]);
        $this->postJson($auth, $sign, $this->headers($b))->assertForbidden();
        $this->getJson($page.'&cursor='.rawurlencode($cursor), $this->headers($b))->assertUnprocessable();
        foreach ([
            ['account_status' => 'suspended'],
            ['age_declaration' => 'underage'],
            ['adult_eligibility_status' => 'review_required', 'age_declaration' => 'self_declared_adult'],
        ] as $attributes) {
            $b->forceFill(['account_status' => 'active', 'age_declaration' => 'unknown', 'adult_eligibility_status' => 'verified', ...$attributes])->save();
            $this->getJson(self::ROOT.'/'.$first, $this->headers($b))->assertForbidden();
            $this->getJson(self::ROOT.'/'.$first, $this->headers($a))->assertNotFound();
        }
        $event = new ConversationChanged([$a->id], 'message_persisted');
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);
        $this->assertSame([], $event->broadcastWith());
    }

    public function test_typing_is_ephemeral_and_only_reaches_an_accepted_conversation_peer(): void
    {
        config(['messaging.enabled' => true, 'messaging.realtime' => false]);
        $sender = $this->adult();
        $peer = $this->adult();
        $id = $this->conversation($sender, $peer);
        $path = self::ROOT.'/'.$id.'/typing';
        $headers = $this->headers($sender);

        Event::fake([ConversationTyping::class]);
        $this->postJson($path, [], $headers)->assertNotFound();
        config(['messaging.realtime' => true]);
        Auth::forgetGuards();
        $this->postJson($path)->assertUnauthorized();
        $this->postJson($path, [], $this->headers($this->adult()))->assertNotFound();
        $this->postJson($path, [], $this->headers($sender))->assertNoContent();
        Event::assertDispatchedOnce(ConversationTyping::class);
        Event::assertDispatched(ConversationTyping::class, fn (ConversationTyping $event): bool => $event->broadcastOn()->name === 'private-messaging.users.'.$peer->id
            && $event->broadcastWith() === ['conversation_id' => $id]);
        $this->assertDatabaseCount('private_messages', 0);
        DB::table('connections')->where('requester_id', $sender->id)->delete();
        $this->postJson($path, [], $headers)->assertNotFound();
        Event::assertDispatchedOnce(ConversationTyping::class);
    }

    public function test_database_rejects_message_sender_outside_conversation(): void
    {
        config(['messaging.enabled' => true]);
        $id = $this->conversation($this->adult(), $this->adult());
        $this->expectException(QueryException::class);
        $this->expectExceptionCode(DB::connection()->getDriverName() === 'pgsql' ? '23503' : '23000');
        DB::table('private_messages')->insert([
            'conversation_id' => $id, 'sender_id' => $this->adult()->id, 'type' => 'text', 'created_at' => now(), ...$this->payload(),
        ]);
    }

    private function adult(): User
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified']);
    }

    private function connect(User $a, User $b): void
    {
        DB::table('connections')->insert([
            'lower_user_id' => min($a->id, $b->id), 'higher_user_id' => max($a->id, $b->id), 'requester_id' => $a->id, 'status' => 'accepted',
        ]);
    }

    private function conversation(User $a, User $b): int
    {
        $this->connect($a, $b);

        return $this->postJson(self::ROOT, ['peer_id' => $b->id], $this->headers($a))->assertCreated()->json('data.id');
    }

    private function payload(string $text = 'Hello'): array
    {
        return ['client_message_id' => (string) Str::uuid(), 'body' => $text];
    }

    private function headers(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }
}
