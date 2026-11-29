<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\User;
use App\Modules\Identity\GoogleTokenVerifier;
use App\Modules\Identity\VerifiedGoogleIdentity;
use App\Modules\Safety\Moderation\Appeals;
use App\Modules\Safety\Moderation\Cases;
use App\Modules\Safety\Moderation\Evidence;
use App\Modules\Safety\Moderation\ReportSources;
use App\Modules\Safety\Moderation\Restrictions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\IsolatedDatabaseTestCase;

final class ModerationOperationsTest extends IsolatedDatabaseTestCase
{
    public function test_concurrent_claims_and_suspension_against_a_user_action_serialize(): void
    {
        config(['database.connections.moderation_fixtures' => config('database.connections.auth_testing')]);
        $fixtures = DB::connection('moderation_fixtures');
        $identity = $fixtures->selectOne('SELECT DATABASE() AS db_name, CURRENT_USER() AS account');
        $this->assertSame('gistkora_test', $identity->db_name);
        $this->assertSame('gistkora_test@127.0.0.1', $identity->account);
        $users = $admins = $workers = [];
        $case = null;
        try {
            foreach (range(1, 2) as $number) {
                $users[] = $fixtures->table('users')->insertGetId(['name' => 'Moderation race fixture', 'email' => Str::uuid().'@example.test']);
                $admins[] = $fixtures->table('administrators')->insertGetId(['name' => 'Race reviewer', 'email' => Str::uuid().'@example.test',
                    'password' => bcrypt(Str::random(32)), 'role' => 'super']);
            }
            $report = $fixtures->table('user_reports')->insertGetId([
                'reporter_id' => $users[0], 'target_id' => $users[1], 'reason' => 'spam', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $case = $fixtures->table('moderation_cases')->insertGetId([
                'source' => 'user_reports', 'report_id' => $report, 'type' => 'account', 'category' => 'spam',
            ]);
            $fixtures->beginTransaction();
            $fixtures->table('moderation_cases')->where('id', $case)->lockForUpdate()->first();
            foreach ($admins as $admin) {
                $worker = new Process([PHP_BINARY, 'tests/Fixtures/social-graph-worker.php', 'moderation-claim', (string) $admin, (string) $case],
                    base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'none'], timeout: 20);
                $workers[] = $worker;
                $worker->start();
                $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')), $worker->getErrorOutput());
            }
            $fixtures->commit();
            $outcomes = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $outcomes[] = trim(str_replace('ready', '', $worker->getOutput()));
            }
            $this->assertEqualsCanonicalizing(['claimed', 'http_409'], $outcomes);
            $this->assertSame(1, $fixtures->table('administrator_audits')->whereIn('administrator_id', $admins)->where('action', 'moderation.assigned')->count());
            $winner = $fixtures->table('moderation_cases')->where('id', $case)->value('assigned_id');
            $fixtures->table('moderation_cases')->where('id', $case)->update(['status' => 'under_review']);
            $fixtures->beginTransaction();
            $fixtures->table('users')->where('id', $users[1])->lockForUpdate()->first();
            $race = [];
            foreach ([['moderation-suspend', $winner], ['moderation-declaration', $users[1]]] as [$action, $actor]) {
                $worker = new Process([PHP_BINARY, 'tests/Fixtures/social-graph-worker.php', $action, (string) $actor, (string) $case],
                    base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'none'], timeout: 20);
                $workers[] = $race[] = $worker;
                $worker->start();
                $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')), $worker->getErrorOutput());
            }
            $fixtures->commit();
            foreach ($race as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
            $this->assertStringContainsString('suspended', $race[0]->getOutput());
            $this->assertContains(trim(str_replace('ready', '', $race[1]->getOutput())), ['declared', 'http_403']);
            $this->assertSame('suspended', $fixtures->table('users')->where('id', $users[1])->value('account_status'));
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            if ($fixtures->transactionLevel() > 0) {
                $fixtures->rollBack();
            }
            $fixtures->table('administrator_audits')->whereIn('administrator_id', $admins)->delete();
            if ($case !== null) {
                $decisions = $fixtures->table('moderation_decisions')->where('case_id', $case)->pluck('id');
                $fixtures->table('essential_account_notices')->whereIn('decision_id', $decisions)->delete();
                $fixtures->table('account_restrictions')->whereIn('decision_id', $decisions)->delete();
                $fixtures->table('moderation_decisions')->whereIn('id', $decisions)->delete();
                $fixtures->table('moderation_cases')->where('id', $case)->delete();
            }
            $fixtures->table('administrators')->whereIn('id', $admins)->delete();
            $fixtures->table('users')->whereIn('id', $users)->delete();
            DB::purge('moderation_fixtures');
        }
    }

    public function test_queue_roles_and_assignment_conflicts(): void
    {
        $reporter = $this->user();
        $owner = $this->user();
        $id = $this->accountCase($reporter, $owner);
        $service = app(Cases::class);
        $analyst = $this->admin('analyst');
        $first = $this->admin('safety');
        $second = $this->admin('safety');
        $this->signInAdmin($analyst);
        $this->get('/admin/moderation-queue')->assertForbidden();
        $this->signInAdmin($first);
        $this->get('/admin/moderation-queue')->assertOk()->assertSee('suspected_underage')->assertDontSee($reporter->email);
        $this->get('/admin/moderation-dashboard')->assertOk()->assertSee('Unassigned');
        $this->denied(403, fn () => $service->assign($analyst, $id, $analyst->id, claim: true));
        $service->assign($first, $id, $first->id, claim: true);
        $this->denied(409, fn () => $service->assign($second, $id, $second->id, claim: true));
        $this->denied(409, fn () => $service->transition($first, $id, 'resolved', 'review_complete'));
        $service->conflict($first, $id);
        $this->denied(403, fn () => $service->assign($first, $id, $first->id, claim: true));
        $service->assign($second, $id, $second->id, claim: true);
        $service->transition($second, $id, 'under_review', 'review_complete');
        $service->note($second, $id, 'Confidential synthetic note');
        $this->assertNotSame('Confidential synthetic note', DB::table('moderation_case_notes')->where('case_id', $id)->value('body'));
        $this->assertTrue(collect($service->history($second, $id))->contains('reason', 'Confidential synthetic note'));
        $this->assertDatabaseHas('moderation_cases', ['id' => $id, 'assigned_id' => $second->id, 'status' => 'under_review']);
        $this->assertDatabaseHas('administrator_audits', ['administrator_id' => $second->id, 'target_id' => $id, 'action' => 'moderation.under_review']);
        $this->assertSame(0, app(ReportSources::class)->import());
    }

    public function test_suspension_revokes_tokens_and_appeals_are_owned_and_independent(): void
    {
        $owner = $this->user();
        $reporter = $this->user();
        $oldToken = $owner->createToken('ordinary', ['account'])->plainTextToken;
        $owner->identities()->create(['provider' => 'google', 'subject' => 'mod-google']);
        $this->mock(GoogleTokenVerifier::class)->shouldReceive('verify')->andReturn(new VerifiedGoogleIdentity('mod-google', $owner->email, null));
        $case = $this->accountCase($reporter, $owner);
        $super = $this->admin('super');
        $this->start($super, $case);
        $data = $this->decision('suspend', ['hours' => 2]);
        $decision = app(Cases::class)->decide($super, $case, $data);
        $this->assertSame($decision, app(Cases::class)->decide($super, $case, $data));
        $this->assertSame(0, $owner->tokens()->count());
        $this->getJson('/api/v1/me', $this->token($oldToken))->assertUnauthorized();
        $restricted = $this->postJson('/api/v1/auth/google', ['id_token' => 'fixture'])->assertOk()
            ->assertJsonPath('data.scope', 'safety-only')->json('data.access_token');
        $headers = $this->token($restricted);
        $this->getJson('/api/v1/me', $headers)->assertForbidden();
        $path = '/api/v1/me/safety';
        $this->getJson($path.'/status', $headers)->assertJsonPath('data.restriction.decision_id', $decision);
        $this->getJson($path.'/notices', $headers)->assertJsonPath('data.items.0.type', 'suspend')->assertDontSee($reporter->email);
        $this->getJson($path.'/decisions', $headers)->assertJsonPath('data.items.0.id', $decision);
        $input = ['decision_id' => $decision, 'explanation' => 'Please review this synthetic restriction.'];
        $appeal = $this->postJson($path.'/appeals', $input, $headers)->assertCreated()->json('data.id');
        $this->assertNotSame($input['explanation'], DB::table('moderation_appeals')->where('id', $appeal)->value('explanation'));
        $this->getJson($path.'/appeals', $headers)->assertJsonPath('data.items.0.explanation', $input['explanation']);
        $this->postJson($path.'/appeals', $input, $headers)->assertConflict();
        $other = $this->token($reporter->createToken('ordinary')->plainTextToken);
        $this->getJson($path.'/appeals/'.$appeal, $other)->assertNotFound();
        $this->postJson($path.'/appeals', $input, $other)->assertNotFound();
        $service = app(Appeals::class);
        $this->denied(403, fn () => $service->review($super, $appeal, 'under_review', 'review_complete'));
        $reviewer = $this->admin('safety');
        $service->review($reviewer, $appeal, 'under_review', 'review_complete');
        $this->assertSame($input['explanation'], $service->explanation($reviewer, $appeal));
        $service->review($reviewer, $appeal, 'accepted', 'review_complete');
        $this->assertSame('suspended', $owner->fresh()->account_status);
        $this->getJson($path.'/appeals/'.$appeal, $this->token($restricted))->assertJsonPath('data.status', 'accepted');
        DB::table('user_blocks')->insert(['blocker_id' => $owner->id, 'blocked_id' => $reporter->id, 'created_at' => now()]);
        app(Cases::class)->decide($super, $case, $this->decision('reinstate'));
        $this->assertSame('active', $owner->fresh()->account_status);
        $this->assertDatabaseHas('user_blocks', ['blocker_id' => $owner->id, 'blocked_id' => $reporter->id]);
        $this->getJson($path.'/status', $this->token($restricted))->assertUnauthorized();
    }

    public function test_expiry_and_eligibility_do_not_implicitly_verify_accounts(): void
    {
        $owner = $this->user();
        $reporter = $this->user();
        $super = $this->admin('super');
        $case = $this->accountCase($reporter, $owner);
        $this->start($super, $case);
        app(Cases::class)->decide($super, $case, $this->decision('suspend', ['hours' => 1]));
        $this->travel(2)->hours();
        $this->assertSame(1, app(Restrictions::class)->expire());
        $this->assertSame(0, app(Restrictions::class)->expire());
        $this->travelBack();
        $this->assertSame('active', $owner->fresh()->account_status);
        DB::table('adult_eligibility_events')->insert([
            'user_id' => $owner->id, 'from_status' => 'pending', 'to_status' => 'review_required', 'reason' => 'self_declared_adult', 'created_at' => now(),
        ]);
        app(Cases::class)->openEligibility($super, $owner->id);
        $review = DB::table('moderation_cases')->where('source', 'eligibility')->value('id');
        app(Cases::class)->transition($super, $review, 'under_review', 'eligibility_concern');
        app(Cases::class)->decide($super, $review, $this->decision('eligibility_reject'));
        $this->assertSame('rejected', $owner->fresh()->adultEligibilityStatus());
        $this->assertFalse($owner->fresh()->canAccessAdultFeatures());
    }

    public function test_private_evidence_and_audio_are_case_scoped_and_audited(): void
    {
        Storage::fake('voice_notes');
        $reporter = $this->user();
        $sender = $this->user();
        $conversation = DB::table('private_conversations')->insertGetId([
            'lower_user_id' => $reporter->id, 'higher_user_id' => $sender->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([$reporter, $sender] as $participant) {
            DB::table('private_conversation_participants')->insert(['conversation_id' => $conversation, 'user_id' => $participant->id]);
        }
        $cases = [];
        foreach (['text', 'voice'] as $kind) {
            $message = DB::table('private_messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $sender->id,
                'client_message_id' => (string) Str::uuid(), 'type' => $kind, 'body' => $kind === 'text' ? 'Private fixture' : '', 'created_at' => now()]);
            if ($kind === 'voice') {
                $key = 'audio/'.Str::uuid().'.m4a';
                Storage::disk('voice_notes')->put($key, 'synthetic audio');
                DB::table('private_message_audio')->insert(['message_id' => $message, 'object_key' => $key, 'source_hash' => str_repeat('f', 64),
                    'duration_ms' => 500, 'size_bytes' => 15, 'mime_type' => 'audio/mp4', 'created_at' => now()]);
            }
            $report = DB::table('private_message_reports')->insertGetId(['message_id' => $message, 'reporter_id' => $reporter->id,
                'reason' => 'harassment', 'created_at' => now(), 'updated_at' => now()]);
            app(ReportSources::class)->import();
            $cases[$kind] = DB::table('moderation_cases')->where('source', 'private_message_reports')->where('report_id', $report)->value('id');
        }
        $moderator = $this->admin('safety');
        $super = $this->admin('super');
        $evidence = app(Evidence::class);
        $this->start($moderator, $cases['text']);
        $this->denied(403, fn () => $evidence->details($moderator, $cases['text'], 'investigation'));
        $this->denied(403, fn () => $evidence->details($super, $cases['text'], 'investigation'));
        app(Cases::class)->assign($super, $cases['text'], $super->id);
        $this->assertStringContainsString('Private fixture', $evidence->details($super, $cases['text'], 'investigation')['text']);
        $this->start($super, $cases['voice']);
        $route = URL::temporarySignedRoute('filament.admin.moderation.audio', now()->addMinute(), [
            'case' => $cases['voice'], 'operator' => $super->id, 'reason' => 'investigation',
        ]);
        $this->signInAdmin($moderator);
        $this->get($route)->assertForbidden();
        $this->signInAdmin($super);
        $this->get('/admin/moderation/'.$cases['voice'].'/audio')->assertForbidden();
        $this->get($route, ['Range' => 'bytes=0-3'])->assertStatus(206)->assertHeader('Content-Type', 'audio/mp4');
        $this->assertDatabaseHas('administrator_audits', ['administrator_id' => $super->id, 'action' => 'moderation.audio_read', 'target_id' => $cases['voice']]);
        app(Cases::class)->flagSpecialist($super, $cases['voice'], 'child_safety');
        $this->get($route)->assertForbidden();
    }

    public function test_reported_post_and_media_lose_access_without_losing_evidence(): void
    {
        Storage::fake('feed_media');
        $owner = $this->user();
        $reporter = $this->user();
        $post = DB::table('posts')->insertGetId(['author_id' => $owner->id, 'body' => 'Retained fixture', 'visibility' => 'public']);
        $key = 'posts/'.Str::uuid().'.jpg';
        Storage::disk('feed_media')->put($key, 'fixture image');
        $media = DB::table('post_media')->insertGetId(['post_id' => $post, 'object_key' => $key, 'width' => 1, 'height' => 1, 'size_bytes' => 13]);
        $report = DB::table('content_reports')->insertGetId(['post_id' => $post, 'reporter_id' => $reporter->id, 'reason' => 'spam', 'created_at' => now(), 'updated_at' => now()]);
        app(ReportSources::class)->import();
        $id = DB::table('moderation_cases')->where('source', 'content_reports')->where('report_id', $report)->value('id');
        $super = $this->admin('super');
        $this->start($super, $id);
        $this->signInAdmin($super);
        $params = ['case' => $id, 'operator' => $super->id, 'reason' => 'investigation'];
        $this->get(URL::temporarySignedRoute('filament.admin.moderation.evidence', now()->addMinute(), $params))
            ->assertOk()->assertSee('Retained fixture')->assertSee('Reported post images')->assertDontSee($key);
        $image = URL::temporarySignedRoute('filament.admin.moderation.image', now()->addMinute(), [...$params, 'image' => $media]);
        $this->get($image)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(URL::temporarySignedRoute('filament.admin.moderation.image', now()->addMinute(), [...$params, 'image' => $media + 1]))->assertNotFound();
        app(Cases::class)->decide($super, $id, $this->decision('remove_content'));
        $this->get($image)->assertForbidden();
        $this->assertDatabaseHas('posts', ['id' => $post, 'body' => 'Retained fixture']);
        $this->assertDatabaseHas('post_media', ['id' => $media, 'object_key' => $key]);
        $headers = $this->token($reporter->createToken('ordinary')->plainTextToken);
        $this->getJson('/api/v1/posts/'.$post, $headers)->assertNotFound();
        $this->getJson('/api/v1/posts/'.$post.'/media/'.$media, $headers)->assertNotFound();
    }

    public function test_community_restriction_and_restore_preserve_memberships(): void
    {
        $owner = $this->user();
        $reporter = $this->user();
        $community = DB::table('communities')->insertGetId(['name' => 'Moderation fixture', 'slug' => 'moderation-fixture',
            'owner_id' => $owner->id, 'description' => 'Community', 'status' => 'active', 'visibility' => 'public']);
        DB::table('community_memberships')->insert(['community_id' => $community, 'user_id' => $owner->id, 'status' => 'active', 'role' => 'owner']);
        $report = DB::table('community_reports')->insertGetId(['community_id' => $community, 'reporter_id' => $reporter->id,
            'reason' => 'spam', 'created_at' => now(), 'updated_at' => now()]);
        app(ReportSources::class)->import();
        $id = DB::table('moderation_cases')->where('source', 'community_reports')->where('report_id', $report)->value('id');
        $super = $this->admin('super');
        $this->start($super, $id);
        app(Cases::class)->decide($super, $id, $this->decision('restrict_community'));
        $ownerHeaders = $this->token($owner->createToken('ordinary')->plainTextToken);
        $this->getJson('/api/v1/communities/'.$community, $ownerHeaders)->assertOk();
        $this->postJson('/api/v1/communities/'.$community.'/posts', ['body' => 'Restricted write'], $ownerHeaders)
            ->assertForbidden()->assertJsonPath('error.code', 'community_activity_restricted');
        app(Cases::class)->decide($super, $id, $this->decision('restore_community'));
        $this->postJson('/api/v1/communities/'.$community.'/posts', ['body' => 'Allowed again'], $ownerHeaders)->assertCreated();
        $report = DB::table('community_reports')->insertGetId(['community_id' => $community, 'reporter_id' => $reporter->id,
            'reason' => 'harassment', 'created_at' => now(), 'updated_at' => now()]);
        app(ReportSources::class)->import();
        $id = DB::table('moderation_cases')->where('source', 'community_reports')->where('report_id', $report)->value('id');
        $this->start($super, $id);
        app(Cases::class)->decide($super, $id, $this->decision('close_community'));
        $headers = $this->token($reporter->createToken('ordinary')->plainTextToken);
        $this->getJson('/api/v1/communities/'.$community, $headers)->assertNotFound();
        app(Cases::class)->decide($super, $id, $this->decision('restore_community'));
        $this->getJson('/api/v1/communities/'.$community, $headers)->assertOk();
        $this->assertDatabaseHas('community_memberships', ['community_id' => $community, 'user_id' => $owner->id, 'role' => 'owner']);
    }

    private function user(): User
    {
        return User::factory()->create(['adult_eligibility_status' => 'verified']);
    }

    private function accountCase(User $reporter, User $owner): int
    {
        $report = DB::table('user_reports')->insertGetId(['reporter_id' => $reporter->id, 'target_id' => $owner->id,
            'reason' => 'suspected_underage', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertGreaterThan(0, app(ReportSources::class)->import());

        return DB::table('moderation_cases')->where('source', 'user_reports')->where('report_id', $report)->value('id');
    }

    private function admin(string $role): Administrator
    {
        $admin = new Administrator;
        $admin->forceFill(['email' => Str::uuid().'@example.test', 'name' => 'Fixture moderator', 'role' => $role,
            'password' => Str::random(32), 'active' => true, 'session_version' => 1])->save();

        return $admin;
    }

    private function signInAdmin(Administrator $admin): void
    {
        $this->actingAs($admin, 'admin')->withSession(['admin.fingerprint' => $admin->sessionFingerprint()]);
    }

    private function start(Administrator $admin, int $case): void
    {
        app(Cases::class)->assign($admin, $case, $admin->id, claim: true);
        app(Cases::class)->transition($admin, $case, 'under_review', 'review_complete');
    }

    private function decision(string $action, array $data = []): array
    {
        return ['operation' => (string) Str::uuid(), 'action' => $action, 'reason' => 'review_complete', ...$data];
    }

    private function token(string $token): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$token];
    }

    private function denied(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('Action was not blocked.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
